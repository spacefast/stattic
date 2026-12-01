import { expect, test } from "bun:test";
import { mkdir, mkdtemp, realpath, rm } from "node:fs/promises";
import os from "node:os";
import path from "node:path";

const engine = path.resolve(import.meta.dir, "../engine");

async function fixture() {
  const temporary = await realpath(await mkdtemp(path.join(os.tmpdir(), "sf-edge-purge-")));
  const root = path.join(temporary, ".stattic/storage");
  await mkdir(root, { recursive: true });
  let available = false;
  let duringDelivery: (() => Promise<void>) | undefined;
  const delivered: string[] = [];
  const actions: string[] = [];
  const server = Bun.serve({
    hostname: "127.0.0.1",
    port: 0,
    async fetch(request) {
      const body = new URLSearchParams(await request.text());
      if (!available) return Response.json({ message: "Unavailable" }, { status: 503 });
      delivered.push(new URL(request.url).pathname);
      actions.push(body.get("wp_action") ?? "");
      const concurrent = duringDelivery;
      duringDelivery = undefined;
      await concurrent?.();
      return Response.json({ message: "OK", data: [] });
    },
  });
  const spawn = (code: string) =>
    Bun.spawn(
      [
        "php",
        "-r",
        [
          "define('ATOMIC_SITE_ID', '123');",
          "define('ATOMIC_SITE_API_KEY', 'test-purge-key');",
          "define('SPACEFAST_EDGE_CACHE_API_BASE', $argv[2]);",
          "require $argv[3] . '/shared/purge.php';",
          "require $argv[3] . '/admin/jobs.php';",
          "$root = $argv[1];",
          code,
        ].join("\n"),
        root,
        `http://127.0.0.1:${server.port}/api/v1.0`,
        engine,
      ],
      { stdin: "pipe", stdout: "pipe", stderr: "pipe" },
    );
  const run = async (code: string) => {
    const process = spawn(code);
    const [stdout, stderr, exitCode] = await Promise.all([
      new Response(process.stdout).text(),
      new Response(process.stderr).text(),
      process.exited,
    ]);
    return { stdout, stderr, exitCode };
  };
  return {
    enableGateway() {
      available = true;
    },
    onDelivery(callback: () => Promise<void>) {
      duringDelivery = callback;
    },
    delivered,
    actions,
    run,
    spawn,
    async [Symbol.asyncDispose]() {
      await server.stop(true);
      await rm(temporary, { recursive: true, force: true });
    },
  };
}

test("accepted purges survive request death and provider failure without acknowledging newer work", async () => {
  await using f = await fixture();
  const accepted = await f.run(`
    function fastcgi_finish_request(): void {}
    $receipt = _stattic_runtime_purge_now($root, ['hostnames' => ['purge.test'], 'reason' => 'publish']);
    echo json_encode($receipt); fflush(STDOUT);
    posix_kill(getmypid(), SIGKILL);
  `);
  expect(accepted.stdout, accepted.stderr).toBe('{"status":"queued","mode":"domain","hosts":1}');
  expect(accepted.exitCode).not.toBe(0);
  expect(f.delivered).toEqual([]);

  const failed = await f.run(`
    $pass = _stattic_runtime_job_maintenance_tick($root, [], microtime(true) + 20);
    echo json_encode($pass['complete']);
  `);
  expect(failed.exitCode, failed.stderr).toBe(0);
  expect(failed.stdout).toBe("false");

  f.enableGateway();
  const drain = `echo json_encode(_stattic_runtime_purge_drain($root, microtime(true) + 20, time() + 3600));`;
  const retried = await f.run(drain);
  expect(retried.exitCode, retried.stderr).toBe(0);
  expect(retried.stdout).toBe("true");
  expect(f.delivered).toEqual(["/api/v1.0/edge-cache/123/purge/purge.test"]);
  expect((await f.run(drain)).stdout).toBe("true");
  expect(f.delivered).toHaveLength(1);

  const enqueue = `_stattic_runtime_purge_enqueue($root, ['purge.test'], 'new_publish');`;
  expect((await f.run(enqueue)).exitCode).toBe(0);
  f.onDelivery(async () => {
    expect((await f.run(enqueue)).exitCode).toBe(0);
  });
  const raced = await f.run(drain);
  expect(raced.exitCode, raced.stderr).toBe(0);
  expect(raced.stdout).toBe("false");
  expect((await f.run(drain)).stdout).toBe("true");
  expect(f.delivered).toHaveLength(3);
});

test("purge delivery waits for the serving mutation and housekeeping recovers a deleted Space", async () => {
  await using f = await fixture();
  f.enableGateway();
  const writer = f.spawn(`
    _stattic_space_write_lock_with($root, 'spc_deleted', STATTIC_LOCK_WAIT, null, static function () use ($root): void {
      $space = _stattic_space_root($root, 'spc_deleted');
      _stattic_runtime_mkdir($space);
      _stattic_runtime_prepare_purge($root, 'spc_deleted', ['deleted.test'], 'space_deleted');
      echo 'prepared'; fflush(STDOUT);
      fgets(STDIN);
      _stattic_runtime_rm_recursive($space);
      posix_kill(getmypid(), SIGKILL);
    });
  `);
  try {
    const ready = await writer.stdout.getReader().read();
    expect(new TextDecoder().decode(ready.value)).toBe("prepared");
    // An unrelated purge on the same host must retain the writer barrier.
    expect(
      (await f.run(`_stattic_runtime_purge_enqueue($root, ['deleted.test'], 'functions');`))
        .exitCode,
    ).toBe(0);
    const blocked = await f.run(
      `echo json_encode(_stattic_runtime_purge_drain($root, microtime(true) + 20));`,
    );
    expect(blocked.exitCode, blocked.stderr).toBe(0);
    expect(blocked.stdout).toBe("false");
    expect(f.delivered).toEqual([]);
    writer.stdin.write("delete\n");
    writer.stdin.end();
    expect(await writer.exited).not.toBe(0);
    const recovered = await f.run(`
      $pass = _stattic_runtime_job_maintenance_tick($root, [], microtime(true) + 20);
      echo json_encode(in_array('edge_purge', $pass['steps'], true));
    `);
    expect(recovered.exitCode, recovered.stderr).toBe(0);
    expect(recovered.stdout).toBe("true");
    expect(f.delivered).toEqual(["/api/v1.0/edge-cache/123/purge/deleted.test"]);
  } finally {
    writer.kill();
    await writer.exited;
  }
});

test("every purge is followed by a second one once in-flight fills have landed", async () => {
  await using f = await fixture();
  f.enableGateway();
  // Drain `offset` seconds from the follow-up's due time, so the result does
  // not depend on which second each PHP process started in.
  const settle = (offset: number) =>
    f.run(`
      $record = _stattic_record_store_get(_stattic_runtime_purge_settle_store($root), 'settle.test');
      $dueAt = is_array($record) ? (int) $record['due_at'] : time();
      echo json_encode(_stattic_runtime_purge_settle_drain($root, microtime(true) + 20, $dueAt + ${offset}));
    `);
  const purge = (reason: string) =>
    f.run(`_stattic_runtime_purge_dispatch($root, ['settle.test'], '${reason}');`);

  expect((await purge("space_access_privatized")).exitCode).toBe(0);
  expect(f.actions).toEqual(["spacefast:space_access_privatized"]);

  // Not before the fills the first purge raced with have landed.
  const early = await settle(-30);
  expect(early.exitCode, early.stderr).toBe(0);
  expect(JSON.parse(early.stdout)).toEqual({ complete: true, next_due_in: 30 });
  expect(f.actions).toHaveLength(1);

  // A later mutation replaces the follow-up with its own, sent under its reason.
  expect((await purge("space_tombstones_updated")).exitCode).toBe(0);
  expect(JSON.parse((await settle(-1)).stdout)).toEqual({ complete: true, next_due_in: 1 });
  expect(f.actions).toHaveLength(2);

  const due = await settle(0);
  expect(due.exitCode, due.stderr).toBe(0);
  expect(JSON.parse(due.stdout)).toEqual({ complete: true, next_due_in: null });
  expect(f.actions).toEqual([
    "spacefast:space_access_privatized",
    "spacefast:space_tombstones_updated",
    "spacefast:space_tombstones_updated_settle",
  ]);
  expect(f.delivered.at(-1)).toBe("/api/v1.0/edge-cache/123/purge/settle.test");
  // Sent once.
  expect(JSON.parse((await settle(3600)).stdout)).toEqual({ complete: true, next_due_in: null });
  expect(f.actions).toHaveLength(3);
});

test("scheduled purge recovery retries the first purge before sending its follow-up", async () => {
  await using f = await fixture();
  const queued = await f.run(
    `_stattic_runtime_purge_enqueue($root, ['first.test'], 'hostname_intent_updated');`,
  );
  expect(queued.exitCode, queued.stderr).toBe(0);
  const settle = () =>
    f.run(`
      require '${engine}/admin/management.php';
      _stattic_runtime_settle_space_purge_route($root, 'spc_purge', []);
    `);
  const waiting = await settle();
  expect(waiting.exitCode, waiting.stderr).toBe(0);
  expect(JSON.parse(waiting.stdout).settle.complete).toBe(false);
  expect(JSON.parse(waiting.stdout).settle.next_due_in).toBeGreaterThan(0);
  expect(f.actions).toEqual([]);

  // Retry is now due and the provider accepts the newly attached hostname.
  // Move the durable clocks instead of sleeping through backoff and settle.
  const due = await f.run(`
    $store = _stattic_runtime_purge_store($root);
    $record = _stattic_runtime_purge_read($store, 'first.test');
    _stattic_record_store_put($store, 'first.test', [...$record, 'next_attempt_at' => 0]);
    $settles = _stattic_runtime_purge_settle_store($root);
    $followup = _stattic_runtime_purge_read($settles, 'first.test');
    _stattic_record_store_put($settles, 'first.test', [...$followup, 'due_at' => 0]);
  `);
  expect(due.exitCode, due.stderr).toBe(0);
  f.enableGateway();
  const recovered = await settle();
  expect(recovered.exitCode, recovered.stderr).toBe(0);
  expect(JSON.parse(recovered.stdout).settle).toEqual({ complete: true, next_due_in: null });
  expect(f.actions).toEqual([
    "spacefast:hostname_intent_updated",
    "spacefast:hostname_intent_updated_settle",
  ]);
  const pending = await f.run(`
    echo json_encode(_stattic_runtime_purge_read(_stattic_runtime_purge_store($root), 'first.test'));
  `);
  expect(pending.stdout, pending.stderr).toBe("null");
  expect(JSON.parse((await settle()).stdout).settle).toEqual({ complete: true, next_due_in: null });
  expect(f.actions).toHaveLength(2);

  // A process can die between persisting the first purge and its follow-up.
  const interrupted = await f.run(`
    _stattic_record_store_put(_stattic_runtime_purge_store($root), 'interrupted.test', [
      'generation' => 'interrupted', 'reason' => 'publish', 'next_attempt_at' => time() + 300,
    ]);
  `);
  expect(interrupted.exitCode, interrupted.stderr).toBe(0);
  const retry = await settle();
  expect(retry.exitCode, retry.stderr).toBe(0);
  expect(JSON.parse(retry.stdout).settle).toEqual({ complete: false, next_due_in: 60 });
});

test("content redirect publication refuses a serving write when its purge cannot be persisted", async () => {
  await using f = await fixture();
  const setup = await f.run(`
    $space = _stattic_space_root($root, 'spc_redirects');
    _stattic_runtime_mkdir($space);
    _stattic_runtime_write_json_atomic($space . '/hostname-intent.json', ['routes' => [['hostname' => 'redirects.test']]]);
    file_put_contents($space . '/content-redirects.json', 'old projection');
    _stattic_runtime_mkdir($root . '/runtime');
    file_put_contents($root . '/runtime/edge-purges', 'blocked');
  `);
  expect(setup.exitCode, setup.stderr).toBe(0);

  const publish = await f.run(`
    class WP_Error {}
    function spacefast_content_require_space_id(): string { return 'spc_redirects'; }
    $GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'] = $root;
    require '${engine}/wordpress/content-admin-api.php';
    spacefast_content_redirect_publish([[
      'enabled' => true,
      'supported' => true,
      'source' => '/old',
      'destination' => '/new',
      'status' => 301,
      'requiresPublishedDestination' => false,
    ]]);
  `);
  expect(publish.stdout).toContain("runtime_mkdir_failed");
  const read = await f.run(
    `echo file_get_contents(_stattic_space_root($root, 'spc_redirects') . '/content-redirects.json');`,
  );
  expect(read.exitCode, read.stderr).toBe(0);
  expect(read.stdout).toBe("old projection");
});

test("provider web requests refuse a missing edge purge credential", () => {
  const attempt = Bun.spawnSync([
    "php",
    "-r",
    `require $argv[1];
    try { _stattic_runtime_require_edge_purge_endpoint('fpm-fcgi'); }
    catch (RuntimeException $error) { echo $error->getMessage(); }`,
    path.join(engine, "shared/purge.php"),
  ]);
  expect(attempt.exitCode, attempt.stderr.toString()).toBe(0);
  expect(attempt.stdout.toString()).toBe("edge_purge_endpoint_unavailable");
});

test("engine revisions invalidate unversioned platform responses once per installed release", async () => {
  await using f = await fixture();
  f.enableGateway();
  const prepare = await f.run(`
    $space = _stattic_space_root($root, 'spc_engine');
    _stattic_runtime_mkdir($space);
    _stattic_runtime_write_json_atomic($space . '/hostname-intent.json', ['routes' => [['hostname' => 'engine.test']]]);
  `);
  expect(prepare.exitCode, prepare.stderr).toBe(0);
  const update = (revision: string) =>
    f.run(`
    require '${engine}/admin/engine-update.php';
    _stattic_engine_update_purge($root, '${revision}');
  `);
  const first = await update("first");
  expect(first.exitCode, first.stderr).toBe(0);
  expect(f.delivered).toHaveLength(1);
  expect((await update("first")).exitCode).toBe(0);
  expect(f.delivered).toHaveLength(1);
  expect((await update("second")).exitCode).toBe(0);
  expect(f.delivered).toHaveLength(2);
});

test("prepared purges drain without re-enqueueing the already-persisted record", async () => {
  await using f = await fixture();
  f.enableGateway();
  const deferred = await f.run(`
    function fastcgi_finish_request(): void {}
    _stattic_space_write_lock_with($root, 'spc_prep', STATTIC_LOCK_WAIT, null, static function () use ($root): void {
      _stattic_runtime_prepare_purge($root, 'spc_prep', ['prep.test'], 'space_tombstones_updated');
      $before = _stattic_runtime_purge_read(_stattic_runtime_purge_store($root), 'prep.test');
      $receipt = _stattic_runtime_purge_now($root, [
        'hostnames' => ['prep.test'],
        'reason' => 'space_tombstones_updated',
        'prepared' => true,
      ]);
      $after = _stattic_runtime_purge_read(_stattic_runtime_purge_store($root), 'prep.test');
      echo json_encode([
        'receipt' => $receipt,
        'same_generation' => is_array($before) && is_array($after) && $before['generation'] === $after['generation'],
      ]);
    });
  `);
  expect(deferred.exitCode, deferred.stderr).toBe(0);
  expect(JSON.parse(deferred.stdout)).toEqual({
    receipt: { status: "queued", mode: "domain", hosts: 1 },
    same_generation: true,
  });
  expect(f.delivered).toEqual(["/api/v1.0/edge-cache/123/purge/prep.test"]);

  const sync = await f.run(`
    _stattic_space_write_lock_with($root, 'spc_prep', STATTIC_LOCK_WAIT, null, static function () use ($root): void {
      _stattic_runtime_prepare_purge($root, 'spc_prep', ['prep-sync.test'], 'space_tombstones_updated');
      $receipt = _stattic_runtime_purge_now($root, [
        'hostnames' => ['prep-sync.test'],
        'reason' => 'space_tombstones_updated',
        'prepared' => true,
      ]);
      $pending = _stattic_runtime_purge_read(_stattic_runtime_purge_store($root), 'prep-sync.test');
      echo json_encode(['receipt' => $receipt, 'pending' => $pending]);
    });
  `);
  expect(sync.exitCode, sync.stderr).toBe(0);
  expect(JSON.parse(sync.stdout)).toEqual({
    receipt: { status: "ok", mode: "domain", hosts: 1 },
    pending: null,
  });
  expect(f.delivered).toEqual([
    "/api/v1.0/edge-cache/123/purge/prep.test",
    "/api/v1.0/edge-cache/123/purge/prep-sync.test",
  ]);
});

test("maintenance_tick reports pending=false once edge purges and settles are clean", async () => {
  await using f = await fixture();
  f.enableGateway();

  const clean = await f.run(`
    $pass = _stattic_runtime_job_maintenance_tick($root, [], microtime(true) + 20);
    echo json_encode(['complete' => $pass['complete'], 'pending' => $pass['pending']]);
  `);
  expect(clean.exitCode, clean.stderr).toBe(0);
  expect(JSON.parse(clean.stdout)).toEqual({ complete: true, pending: false });

  // After a purge drains, its 60s settle follow-up is still on disk so pending stays true.
  const withSettle = await f.run(`
    _stattic_runtime_purge_enqueue($root, ['pending.test'], 'publish');
    $pass = _stattic_runtime_job_maintenance_tick($root, [], microtime(true) + 20);
    echo json_encode(['complete' => $pass['complete'], 'pending' => $pass['pending']]);
  `);
  expect(withSettle.exitCode, withSettle.stderr).toBe(0);
  expect(JSON.parse(withSettle.stdout)).toEqual({ complete: true, pending: true });

  // Once the settle follow-up drains, pending returns to false.
  const afterSettle = await f.run(`
    $record = _stattic_record_store_get(_stattic_runtime_purge_settle_store($root), 'pending.test');
    $dueAt = is_array($record) ? (int) $record['due_at'] : time();
    _stattic_runtime_purge_settle_drain($root, microtime(true) + 20, $dueAt + 1);
    $pass = _stattic_runtime_job_maintenance_tick($root, [], microtime(true) + 20);
    echo json_encode(['complete' => $pass['complete'], 'pending' => $pass['pending']]);
  `);
  expect(afterSettle.exitCode, afterSettle.stderr).toBe(0);
  expect(JSON.parse(afterSettle.stdout)).toEqual({ complete: true, pending: false });

  // A Space with Functions config or uploaded storage objects keeps pending=true
  // so runtime-lane purges stay on the active housekeeping cadence.
  const withFunctions = await f.run(`
    $fnDir = $root . '/spaces/spc_fn/versions/ver_1/functions';
    _stattic_runtime_mkdir($fnDir);
    file_put_contents($fnDir . '/config.json', json_encode(['purge' => ['token' => 'tok']]));
    $pass = _stattic_runtime_job_maintenance_tick($root, [], microtime(true) + 20);
    _stattic_runtime_rm_recursive($root . '/spaces/spc_fn');
    echo json_encode(['complete' => $pass['complete'], 'pending' => $pass['pending']]);
  `);
  expect(withFunctions.exitCode, withFunctions.stderr).toBe(0);
  expect(JSON.parse(withFunctions.stdout)).toEqual({ complete: true, pending: true });

  const withZeroV2 = await f.run(`
    $zeroDir = $root . '/spaces/spc_zero_v2/versions/ver_1/.zero-compiled';
    _stattic_runtime_mkdir($zeroDir);
    file_put_contents($zeroDir . '/manifest.json', json_encode(['version' => 2]));
    $pass = _stattic_runtime_job_maintenance_tick($root, [], microtime(true) + 20);
    _stattic_runtime_rm_recursive($root . '/spaces/spc_zero_v2');
    echo json_encode(['complete' => $pass['complete'], 'pending' => $pass['pending']]);
  `);
  expect(withZeroV2.exitCode, withZeroV2.stderr).toBe(0);
  expect(JSON.parse(withZeroV2.stdout)).toEqual({ complete: true, pending: true });

  const withUpload = await f.run(`
    $uploadDir = $root . '/spaces/spc_up/uploads/objects';
    _stattic_runtime_mkdir($uploadDir);
    file_put_contents($uploadDir . '/0123456789abcdef0123456789abcdef.json', json_encode(['id' => '0123456789abcdef0123456789abcdef']));
    $pass = _stattic_runtime_job_maintenance_tick($root, [], microtime(true) + 20);
    _stattic_runtime_rm_recursive($root . '/spaces/spc_up');
    echo json_encode(['complete' => $pass['complete'], 'pending' => $pass['pending']]);
  `);
  expect(withUpload.exitCode, withUpload.stderr).toBe(0);
  expect(JSON.parse(withUpload.stdout)).toEqual({ complete: true, pending: true });
});

test("housekeeping drains production hostnames ahead of previews, tombstones, and legacy records", async () => {
  await using f = await fixture();
  f.enableGateway();
  const enqueue = await f.run(`
    $intent = [
      'routes' => [
        ['hostname' => 'dashboard--v14607.view.fast', 'target' => ['type' => 'version']],
        ['hostname' => 'dashboard--br-feat.view.fast', 'target' => ['type' => 'version']],
        ['hostname' => 'dashboard.view.fast', 'target' => ['type' => 'route']],
      ],
    ];
    $tombstones = [
      'hostnames' => ['aaa-retired.view.fast', 'dashboard.view.fast'],
    ];
    $sweep = _stattic_runtime_access_sweep_entries($intent, $tombstones);
    _stattic_runtime_purge_enqueue($root, $sweep['hostnames'], 'space_access_privatized', [], $sweep['priorities']);
    // Re-enqueuing a pending production host at lower priority keeps its higher urgency.
    _stattic_runtime_purge_enqueue(
      $root,
      ['dashboard.view.fast'],
      'space_tombstones_updated',
      [],
      ['dashboard.view.fast' => STATTIC_RUNTIME_PURGE_PRIORITY_TOMBSTONE],
    );
    // Untagged enqueues default to preview priority so unknown/orphaned hosts cannot claim the live tier.
    _stattic_runtime_purge_enqueue($root, ['aaa-untagged.view.fast'], 'space_repaired');
    // Simulate a legacy record written before priority existed, sorting ahead of dashboard.view.fast in ASCII.
    _stattic_record_store_put(_stattic_runtime_purge_store($root), 'dashboard--legacy.view.fast', [
      'generation' => 'legacy-gen',
      'mutation_locks' => [],
      'reason' => 'space_access_privatized',
      'created_at' => time() - 10,
      'attempts' => 0,
      'next_attempt_at' => 0,
    ]);
    // Re-enqueuing a legacy record at tombstone priority preserves its implicit preview tier (1).
    _stattic_runtime_purge_enqueue(
      $root,
      ['dashboard--legacy.view.fast'],
      'space_tombstones_updated',
      [],
      ['dashboard--legacy.view.fast' => STATTIC_RUNTIME_PURGE_PRIORITY_TOMBSTONE],
    );
  `);
  expect(enqueue.exitCode, enqueue.stderr).toBe(0);

  const drained = await f.run(
    `echo json_encode(_stattic_runtime_purge_drain($root, microtime(true) + 20));`,
  );
  expect(drained.exitCode, drained.stderr).toBe(0);
  expect(drained.stdout).toBe("true");
  expect(f.delivered).toEqual([
    "/api/v1.0/edge-cache/123/purge/dashboard.view.fast",
    "/api/v1.0/edge-cache/123/purge/aaa-untagged.view.fast",
    "/api/v1.0/edge-cache/123/purge/dashboard--br-feat.view.fast",
    "/api/v1.0/edge-cache/123/purge/dashboard--legacy.view.fast",
    "/api/v1.0/edge-cache/123/purge/dashboard--v14607.view.fast",
    "/api/v1.0/edge-cache/123/purge/aaa-retired.view.fast",
  ]);

  // Settle drain preserves the same priority order. Normalize due_at so
  // second-boundary ticks between enqueues do not perturb tie-breaking.
  f.delivered.length = 0;
  const settled = await f.run(`
    $settles = _stattic_runtime_purge_settle_store($root);
    $commonDueAt = time() + 60;
    foreach ([
      'dashboard.view.fast',
      'aaa-untagged.view.fast',
      'dashboard--br-feat.view.fast',
      'dashboard--legacy.view.fast',
      'dashboard--v14607.view.fast',
      'aaa-retired.view.fast',
    ] as $host) {
      $rec = _stattic_runtime_purge_read($settles, $host);
      if (is_array($rec)) {
        $rec['due_at'] = $commonDueAt;
        _stattic_record_store_put($settles, $host, $rec);
      }
    }
    echo json_encode(_stattic_runtime_purge_settle_drain($root, microtime(true) + 20, $commonDueAt + 60));
  `);
  expect(settled.exitCode, settled.stderr).toBe(0);
  expect(JSON.parse(settled.stdout)).toEqual({ complete: true, next_due_in: null });
  expect(f.delivered).toEqual([
    "/api/v1.0/edge-cache/123/purge/dashboard.view.fast",
    "/api/v1.0/edge-cache/123/purge/aaa-untagged.view.fast",
    "/api/v1.0/edge-cache/123/purge/dashboard--br-feat.view.fast",
    "/api/v1.0/edge-cache/123/purge/dashboard--legacy.view.fast",
    "/api/v1.0/edge-cache/123/purge/dashboard--v14607.view.fast",
    "/api/v1.0/edge-cache/123/purge/aaa-retired.view.fast",
  ]);
});

test("a due production retry still drains ahead of untouched previews while a not-yet-due host does not block due work", async () => {
  await using f = await fixture();
  f.enableGateway();
  const now = Math.floor(Date.now() / 1000);
  const setup = await f.run(`
    $store = _stattic_runtime_purge_store($root);
    _stattic_record_store_ensure($store);
    _stattic_record_store_put($store, 'dashboard--v1.view.fast', [
      'generation' => 'g-preview',
      'mutation_locks' => [],
      'reason' => 'space_access_privatized',
      'priority' => STATTIC_RUNTIME_PURGE_PRIORITY_PREVIEW,
      'created_at' => ${now - 60},
      'attempts' => 0,
      'next_attempt_at' => 0,
    ]);
    _stattic_record_store_put($store, 'dashboard.view.fast', [
      'generation' => 'g-prod-due',
      'mutation_locks' => [],
      'reason' => 'space_access_privatized',
      'priority' => STATTIC_RUNTIME_PURGE_PRIORITY_PRODUCTION,
      'created_at' => ${now - 60},
      'attempts' => 1,
      'next_attempt_at' => ${now - 1},
    ]);
    _stattic_record_store_put($store, 'later.view.fast', [
      'generation' => 'g-prod-future',
      'mutation_locks' => [],
      'reason' => 'space_access_privatized',
      'priority' => STATTIC_RUNTIME_PURGE_PRIORITY_PRODUCTION,
      'created_at' => ${now - 60},
      'attempts' => 1,
      'next_attempt_at' => ${now + 300},
    ]);
  `);
  expect(setup.exitCode, setup.stderr).toBe(0);

  const drained = await f.run(
    `echo json_encode(_stattic_runtime_purge_drain($root, microtime(true) + 20, ${now}));`,
  );
  expect(drained.exitCode, drained.stderr).toBe(0);
  // Not complete because later.view.fast is still backed off.
  expect(drained.stdout).toBe("false");
  expect(f.delivered).toEqual([
    "/api/v1.0/edge-cache/123/purge/dashboard.view.fast",
    "/api/v1.0/edge-cache/123/purge/dashboard--v1.view.fast",
  ]);
});

test("settle drain honors an expired deadline up front, isolates invalid records, and re-enqueue repairs corrupted settles", async () => {
  await using f = await fixture();
  f.enableGateway();
  const now = Math.floor(Date.now() / 1000);
  const setup = await f.run(`
    $settles = _stattic_runtime_purge_settle_store($root);
    _stattic_record_store_ensure($settles);
    // Corrupt follow-up record for a hostname sorting ahead of healthy.view.fast.
    file_put_contents($settles['root'] . '/aaa-corrupt.view.fast.json', '{not-json');
    _stattic_record_store_put($settles, 'healthy.view.fast', [
      'generation' => 'g-healthy',
      'reason' => 'route_updated',
      'priority' => STATTIC_RUNTIME_PURGE_PRIORITY_PRODUCTION,
      'attempts' => 0,
      'due_at' => ${now - 10},
    ]);
  `);
  expect(setup.exitCode, setup.stderr).toBe(0);

  // Already-expired deadline returns immediately without scanning/throwing on aaa-corrupt.
  const expired = await f.run(
    `echo json_encode(_stattic_runtime_purge_settle_drain($root, microtime(true) - 1, ${now}));`,
  );
  expect(expired.exitCode, expired.stderr).toBe(0);
  expect(JSON.parse(expired.stdout)).toEqual({ complete: false, next_due_in: 0 });
  expect(f.delivered).toEqual([]);

  // With budget, healthy.view.fast is delivered before aaa-corrupt throws.
  const partial = await f.run(`
    try {
      _stattic_runtime_purge_settle_drain($root, microtime(true) + 20, ${now});
      echo 'ok';
    } catch (RuntimeException $error) {
      echo $error->getMessage();
    }
  `);
  expect(partial.exitCode, partial.stderr).toBe(0);
  expect(partial.stdout).toBe("edge_purge_record_unavailable");
  expect(f.delivered).toEqual(["/api/v1.0/edge-cache/123/purge/healthy.view.fast"]);

  // Re-enqueue replaces the corrupted follow-up record cleanly.
  const repaired = await f.run(`
    _stattic_runtime_purge_enqueue(
      $root,
      ['aaa-corrupt.view.fast'],
      'route_updated',
      [],
      ['aaa-corrupt.view.fast' => STATTIC_RUNTIME_PURGE_PRIORITY_PRODUCTION],
    );
    $record = _stattic_runtime_purge_read(_stattic_runtime_purge_settle_store($root), 'aaa-corrupt.view.fast');
    echo json_encode(['reason' => $record['reason'], 'priority' => $record['priority']]);
  `);
  expect(repaired.exitCode, repaired.stderr).toBe(0);
  expect(JSON.parse(repaired.stdout)).toEqual({ reason: "route_updated", priority: 0 });
});

test("tombstone purge priorities preserve live and preview intent tiers for overlapping hostnames", async () => {
  await using f = await fixture();
  const result = await f.run(`
    $intent = [
      'routes' => [
        ['hostname' => 'live.view.fast', 'target' => ['type' => 'route']],
        ['hostname' => 'live--v2.view.fast', 'target' => ['type' => 'version']],
      ],
    ];
    $hosts = ['live.view.fast', 'live--v2.view.fast', 'retired.view.fast'];
    $priorities = _stattic_runtime_tombstone_purge_priorities($intent, $hosts);
    _stattic_runtime_purge_enqueue($root, $hosts, 'space_tombstones_updated', [], $priorities);
    $store = _stattic_runtime_purge_store($root);
    echo json_encode([
      'live' => _stattic_runtime_purge_read($store, 'live.view.fast')['priority'] ?? null,
      'preview' => _stattic_runtime_purge_read($store, 'live--v2.view.fast')['priority'] ?? null,
      'tombstone' => _stattic_runtime_purge_read($store, 'retired.view.fast')['priority'] ?? null,
    ]);
  `);
  expect(result.exitCode, result.stderr).toBe(0);
  expect(JSON.parse(result.stdout)).toEqual({ live: 0, preview: 1, tombstone: 2 });
});
