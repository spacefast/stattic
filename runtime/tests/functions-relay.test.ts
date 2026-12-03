// The Functions relay, end to end, against a real MySQL and a real PHP origin.
//
// `unit.php` proves the token verifier refuses what it should. Nothing else
// proves a dispatched worker's HTTPS callback reaches the in-process database
// broker, executes SQL and comes back, or that the credential's grant decides
// whether it may. So this drives the real engine over HTTP: an Ed25519 relay
// token minted by the harness key, posted to the real route in serve.php,
// answered by the in-process MySQL broker (db-broker.php; service frames still
// run the real `service-broker` subprocess) against a real MySQL 8.4 container.
import { afterAll, beforeAll, expect, test } from "bun:test";
import { once } from "node:events";
import { readFileSync, rmSync, writeFileSync } from "node:fs";
import net from "node:net";
import os from "node:os";
import path from "node:path";

import { Window } from "happy-dom";
import { z } from "zod";

import {
  enableSpaceMailEndpoint,
  apiJson,
  createDeclaredSession,
  deploy,
  errorCode,
  finalize,
  finalizeRaw,
  get,
  holdAdmissionSlots,
  publicAccessConfig,
  putRoute,
  type Runtime,
  RUNTIME_HTTP_API_BASE,
  RUNTIME_INSTANCE_ID,
  selfSignedCertificate,
  signToken,
  startRuntime,
  uploadSessionBlobs,
} from "./harness.ts";
import {
  type MysqlContainer,
  MYSQL_SETUP_TIMEOUT_MS,
  startMysqlContainer,
  stopMysqlContainers,
} from "./mysql-container.ts";

const HOST = "functions-relay.test";
const SPACE_ID = "spc_fx_relay";
const VERSION_ID = "ver_fx_relay_1";
const MYSQL_ROOT_PASSWORD = "fx-relay-secret-pw";
const MYSQL_DATABASE = "fx_relay_test";

let rt: Runtime;
let mysql: MysqlContainer;

/**
 * The provider's own `DB_*` tuple, which is what a wp.cloud box actually
 * exposes. Deliberately NOT `SPACEFAST_ZERO_DATABASE_URL`: that reserved name is
 * the one an unbound broker can already see, so injecting it hid a drain that
 * never resolved provider credentials at all. Supplying the tuple keeps the real
 * credential handoff under test.
 */
function providerDatabaseEnv() {
  const url = new URL(mysql.url);
  return {
    DB_HOST: `${url.hostname}${url.port ? `:${url.port}` : ""}`,
    DB_NAME: decodeURIComponent(url.pathname.replace(/^\//, "")),
    DB_USER: decodeURIComponent(url.username),
    DB_PASSWORD: decodeURIComponent(url.password),
  };
}
const connectorFrames: Array<{ authorization: string | null; path: string; body: unknown }> = [];
const connectorServer = Bun.serve({
  hostname: "127.0.0.1",
  port: 0,
  async fetch(request) {
    connectorFrames.push({
      authorization: request.headers.get("authorization"),
      path: new URL(request.url).pathname,
      body: await request.json(),
    });
    return Response.json({
      state: { code: "ok", message: "Connected." },
      run: { result: { id: "issue_relay" } },
    });
  },
});

const wpMailCapturePath = path.join(
  os.tmpdir(),
  `stattic-relay-wp-mail-${Date.now()}-${Math.random().toString(16).slice(2)}.jsonl`,
);

/** Every message wp_mail() has been handed on this site so far. */
function wpMailCaptures(): Array<{
  to: string[];
  subject: string;
  headers: string[];
  host: string;
  serverName: string;
}> {
  const lines = readFileSync(wpMailCapturePath, "utf8")
    .split("\n")
    .filter((line) => line.trim() !== "");
  // SAFETY: the wp-load.php stub in beforeAll writes exactly this shape, one
  // JSON object per line, and nothing else appends to the capture file.
  return lines.map(
    (line) =>
      JSON.parse(line) as {
        to: string[];
        subject: string;
        headers: string[];
        host: string;
        serverName: string;
      },
  );
}

// Must match SPACEFAST_RUNTIME_LOG_MARKER in engine/shared/runtime-log.php and
// RUNTIME_LOG_MARKER in the control plane's observability.ts.
const RUNTIME_LOG_MARKER = "sf-log/1 ";
const runtimeLogPath = path.join(
  os.tmpdir(),
  `stattic-relay-log-${Date.now()}-${Math.random().toString(16).slice(2)}.log`,
);

type RuntimeLogRecord = {
  id: string;
  timestamp: string;
  level: string;
  requestId: string | null;
  versionId: string | null;
  handlerName: string | null;
  message: string;
  metadata: Record<string, unknown>;
};

/** Every record the engine has written to PHP's error log so far. */
function runtimeLogRecords(): RuntimeLogRecord[] {
  return readFileSync(runtimeLogPath, "utf8")
    .split("\n")
    .flatMap((line) => {
      const marker = line.indexOf(RUNTIME_LOG_MARKER);
      if (marker < 0) return [];
      try {
        return [JSON.parse(line.slice(marker + RUNTIME_LOG_MARKER.length)) as RuntimeLogRecord];
      } catch {
        return [];
      }
    });
}

async function postLogs(body: unknown, token: string | null): Promise<Response> {
  return await fetch(`${rt.baseUrl}/__spacefast/functions/logs`, {
    method: "POST",
    headers: {
      host: HOST,
      "content-type": "application/json",
      ...(token ? { authorization: `Bearer ${token}` } : {}),
    },
    body: typeof body === "string" ? body : JSON.stringify(body),
  });
}

/** A relay credential exactly as the control plane mints one at finalize. */
function relayToken(overrides: Record<string, unknown> = {}): string {
  return signToken({
    aud: "spacefast-functions-relay",
    runtime_instance_id: RUNTIME_INSTANCE_ID,
    space_id: SPACE_ID,
    version_id: VERSION_ID,
    ownership_revision: null,
    capabilities: ["db.read", "db.write"],
    ...overrides,
  });
}

async function relay(
  body: unknown,
  token: string | null,
  broker?: string,
  invocation?: string,
): Promise<Response> {
  return await fetch(`${rt.baseUrl}/__spacefast/functions/relay`, {
    method: "POST",
    headers: {
      host: HOST,
      "content-type": "application/json",
      ...(token ? { authorization: `Bearer ${token}` } : {}),
      // The outbound gateway sets this outside the isolate. Tenant code cannot
      // forge it, so a test that sets it is standing in for the gateway.
      ...(broker ? { "sf-fx-broker": broker } : {}),
      ...(invocation ? { "sf-fx-invocation": invocation } : {}),
    },
    body: typeof body === "string" ? body : JSON.stringify(body),
  });
}

beforeAll(async () => {
  mysql = await startMysqlContainer({
    namePrefix: "sf-fx-relay",
    database: MYSQL_DATABASE,
    rootPassword: MYSQL_ROOT_PASSWORD,
  });
  mysql.exec("CREATE TABLE notes (id INT AUTO_INCREMENT PRIMARY KEY, body VARCHAR(255) NOT NULL);");

  rt = await startRuntime({
    // The log intake exists so a record reaches PHP's error log, the only stream
    // the provider ships off the box. Pointing it at a file lets the test read
    // back what a deployment sees through the provider's log API.
    atomicData: {
      SPACEFAST_API_BASE_URL: connectorServer.url.toString(),
      SPACEFAST_FUNCTIONS_DISPATCH_TOKEN: "",
    },
    phpIni: { log_errors: "1", error_log: runtimeLogPath },
    env: {
      ...providerDatabaseEnv(),
      SPACEFAST_TEST_WP_MAIL_CAPTURE: wpMailCapturePath,
      PHP_CLI_SERVER_WORKERS: "4",
    },
  });
  enableSpaceMailEndpoint(rt);
  writeFileSync(wpMailCapturePath, "");
  writeFileSync(
    path.join(rt.root, "wp-load.php"),
    [
      "<?php",
      "if (is_file(getenv('SPACEFAST_TEST_WP_MAIL_CAPTURE') . '.dead')) { echo '<h1>Error establishing a database connection</h1>'; exit; }",
      "function add_action(string $name, callable $callback): void { $GLOBALS['sf_mail_hook'] = $callback; }",
      "function remove_action(string $name, callable $callback): void { unset($GLOBALS['sf_mail_hook']); }",
      "function wp_mail(array $to, string $subject, string $message, array $headers): bool {",
      "  $host = $_SERVER['HTTP_HOST'] ?? ''; $serverName = $_SERVER['SERVER_NAME'] ?? '';",
      `  file_put_contents(${JSON.stringify(wpMailCapturePath)}, json_encode(compact('to', 'subject', 'message', 'headers', 'host', 'serverName')) . PHP_EOL, FILE_APPEND);`,
      "  return $subject !== 'Reject';",
      "}",
      "",
    ].join("\n"),
  );
  await deploy(rt, {
    spaceId: SPACE_ID,
    versionId: VERSION_ID,
    metadata: { mode: "website", title: "Functions relay" },
    functions: functionsFinalize("functions.test"),
    // The version's one connector credential, which the worker's broker reads.
    finalize: { connectors_token: "version-connectors-token" },
    files: { "index.html": "<h1>static</h1>\n" },
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website", site_title: "Functions relay" }),
      production_hostnames: [HOST],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
}, MYSQL_SETUP_TIMEOUT_MS + 120_000);

afterAll(async () => {
  await rt?.stop?.();
  stopMysqlContainers();
  connectorServer.stop(true);
});

test("a granted credential brokers real SQL against real MySQL", async () => {
  const write = await relay(
    { mode: "execute", sql: "INSERT INTO notes (body) VALUES (?)", params: ["from-the-relay"] },
    relayToken(),
  );
  // Body in the failure message: every refusal here shares a status, so a bare
  // status would not say which check refused.
  const writeText = await write.text();
  expect(`${write.status} ${writeText}`).toStartWith("200");
  const writeBody = JSON.parse(writeText) as { ok: boolean; affectedRows?: number };
  expect(writeBody.ok, writeText).toBe(true);

  // Read it back out of band: the assertion is that the row exists in MySQL,
  // not that the broker said it did.
  expect(mysql.exec("SELECT body FROM notes;")).toContain("from-the-relay");

  const read = await relay({ mode: "query", sql: "SELECT body FROM notes" }, relayToken());
  expect(read.status).toBe(200);
  const readBody = (await read.json()) as { ok: boolean; rows?: unknown[] };
  expect(readBody.ok).toBe(true);
  expect(JSON.stringify(readBody.rows)).toContain("from-the-relay");
});

test("a credential claiming only edge-side capabilities gets no relay authority", async () => {
  // The Next cache lives with the worker on the edge; a credential that names
  // it (or any other non-database capability) holds nothing the relay serves.
  const response = await relay(
    { mode: "query", sql: "SELECT 1" },
    relayToken({ capabilities: ["next.cache", "fetch", "log"] }),
  );
  expect(response.status).toBe(403);
  expect((await response.json()) as { code?: string }).toMatchObject({ code: "relay_forbidden" });
});

test("the relay refuses a caller with no credential at all", async () => {
  const response = await relay({ mode: "query", sql: "SELECT 1" }, null);
  expect(response.status).toBe(401);
  const body = (await response.json()) as { code?: string };
  expect(body.code).toBe("relay_unauthorized");
});

test("every scope claim in the credential is enforced by the live route", async () => {
  // unit.php proves the verifier refuses these; this proves the route calls the
  // verifier at all.
  const tampered: Array<[string, Record<string, unknown>]> = [
    ["another space", { space_id: "spc_other" }],
    ["another runtime", { runtime_instance_id: "rti_other" }],
    ["a version this origin never had", { version_id: "ver_missing" }],
    ["the bundle audience", { aud: "spacefast-functions-bundle" }],
  ];
  for (const [name, override] of tampered) {
    const response = await relay({ mode: "query", sql: "SELECT 1" }, relayToken(override));
    expect(response.status, name).toBe(401);
    const body = (await response.json()) as { code?: string; rows?: unknown };
    // The refusal must be the verifier's, and it must have stopped before the
    // database: a scoped-out caller never learns whether the query would work.
    expect(body.code, name).toBe("relay_unauthorized");
    expect(body.rows, name).toBeUndefined();
  }
});

test("ownership projection revokes retained relay credentials", async () => {
  await putRoute(rt, SPACE_ID, "production", {
    version_id: VERSION_ID,
    config: {
      ...publicAccessConfig({ mode: "website", site_title: "Functions relay" }),
      ownership_revision: "new-owner",
    },
  });
  try {
    const stale = await relay({ mode: "query", sql: "SELECT 1" }, relayToken());
    expect(stale.status).toBe(401);
    const current = await relay(
      { mode: "query", sql: "SELECT 1 AS current_owner" },
      relayToken({ ownership_revision: "new-owner" }),
    );
    expect(current.status).toBe(200);
    // A credential minted before ownership binding has no revision claim.
    const unbound = signToken({
      iat: Math.floor(Date.now() / 1000),
      aud: "spacefast-functions-relay",
      runtime_instance_id: RUNTIME_INSTANCE_ID,
      space_id: SPACE_ID,
      version_id: VERSION_ID,
      capabilities: ["db.read", "db.write"],
    });
    const unboundAfterUnknownRevision = await relay({ mode: "query", sql: "SELECT 1" }, unbound);
    expect(unboundAfterUnknownRevision.status).toBe(401);
    const projectRevision = (revision: string | null) =>
      putRoute(rt, SPACE_ID, "production", {
        version_id: VERSION_ID,
        config: {
          ...publicAccessConfig({ mode: "website", site_title: "Functions relay" }),
          ownership_revision: revision,
        },
      });
    // Without a projected revision there is nothing to judge the credential by.
    await projectRevision(null);
    const unboundWithoutRevision = await relay({ mode: "query", sql: "SELECT 1" }, unbound);
    expect(unboundWithoutRevision.status).toBe(401);
    await projectRevision(new Date(Date.now() - 5_000).toISOString());
    const unboundAfterOwnership = await relay({ mode: "query", sql: "SELECT 1" }, unbound);
    expect(unboundAfterOwnership.status).toBe(200);
    await projectRevision(new Date(Date.now() + 10 * 60_000).toISOString());
    const unboundBeforeTransfer = await relay({ mode: "query", sql: "SELECT 1" }, unbound);
    expect(unboundBeforeTransfer.status).toBe(401);
  } finally {
    await putRoute(rt, SPACE_ID, "production", {
      version_id: VERSION_ID,
      config: {
        ...publicAccessConfig({ mode: "website", site_title: "Functions relay" }),
        ownership_revision: null,
      },
    });
  }
});

test("a credential signed by a key that is not the runtime's is refused", async () => {
  // Without this the other assertions are advisory: they would also pass if the
  // route never checked the signature.
  const forged = signToken(
    {
      aud: "spacefast-functions-relay",
      runtime_instance_id: RUNTIME_INSTANCE_ID,
      space_id: SPACE_ID,
      version_id: VERSION_ID,
      capabilities: ["db.read", "db.write"],
    },
    { rogueKey: true },
  );
  const response = await relay({ mode: "query", sql: "SELECT 1" }, forged);
  expect(response.status).toBe(401);
});

test("a Functions grant writes and reads the space storage without a Zero capsule", async () => {
  const token = relayToken({ capabilities: ["storage.read", "storage.write"] });
  const uploaded = await fetch(`${rt.baseUrl}/storage`, {
    method: "POST",
    headers: {
      host: HOST,
      authorization: `Bearer ${token}`,
      "content-type": "text/plain",
      "sf-fx-broker": "storage",
    },
    body: "shared storage bytes",
  });
  const uploadText = await uploaded.text();
  expect(`${uploaded.status} ${uploadText}`).toStartWith("201");
  const object = JSON.parse(uploadText) as { id: string; url: string };
  expect(object.id).toMatch(/^[a-f0-9]{32}$/);

  const stored = await fetch(`${rt.baseUrl}/storage/${object.id}`, {
    headers: {
      host: HOST,
      authorization: `Bearer ${token}`,
      "sf-fx-broker": "storage",
    },
  });
  expect(`${stored.status} ${await stored.text()}`).toBe("200 shared storage bytes");

  // The keyed visitor URL resolves the record the Function just wrote. There
  // is one record store and one CAS, not a Functions facade over capsule data.
  const objectUrl = new URL(object.url);
  const visitor = await get(rt, HOST, `${objectUrl.pathname}${objectUrl.search}`);
  expect(`${visitor.status} ${await visitor.text()}`).toBe("200 shared storage bytes");
});

test("a credential granting nothing reaches no database at all", async () => {
  const response = await relay(
    { mode: "query", sql: "SELECT 1" },
    relayToken({ capabilities: [] }),
  );
  expect(response.status).toBe(403);
  const body = (await response.json()) as { code?: string };
  expect(body.code).toBe("relay_forbidden");
});

test("a read-only grant cannot write, and the write does not land", async () => {
  // The grant travels inside the signed credential: the broker never looks up
  // what a caller may do.
  const token = relayToken({ capabilities: ["db.read"] });
  const read = await relay({ mode: "query", sql: "SELECT 1 AS permitted" }, token);
  expect(read.status).toBe(200);
  expect((await read.json()) as { ok?: boolean }).toMatchObject({ ok: true });

  const before = mysql.exec("SELECT COUNT(*) FROM notes;");
  const response = await relay(
    { mode: "query", sql: "INSERT INTO notes (body) VALUES (?)", params: ["should-not-land"] },
    token,
  );
  const body = (await response.json()) as { ok?: boolean; code?: string };
  expect(body.ok).not.toBe(true);
  expect(body.code).toBe("zero_db_capability_denied");
  expect(mysql.exec("SELECT COUNT(*) FROM notes;")).toBe(before);
  expect(mysql.exec("SELECT body FROM notes;")).not.toContain("should-not-land");
});

test("a preview version with no D1 database cannot reach the live database through the raw lane", async () => {
  // Live D1 tables and WordPress share the box's MySQL with the raw lane. A
  // preview's `env.DB` frame names no D1 binding, and its version declares
  // none, so only the preview decision keeps it off live rows.
  mysql.exec(
    "CREATE TABLE sf_d1_fx_live_probe (slug VARCHAR(64) PRIMARY KEY); INSERT INTO sf_d1_fx_live_probe VALUES ('live-row');" +
      "CREATE TABLE wp_options (option_name VARCHAR(64) PRIMARY KEY, option_value TEXT); INSERT INTO wp_options VALUES ('siteurl', 'https://live.test');",
  );
  await deploy(rt, {
    spaceId: SPACE_ID,
    versionId: "ver_fx_raw_preview",
    metadata: { mode: "website", title: "Raw lane preview" },
    files: { "index.html": "preview" },
    functions: functionsFinalize("functions.test"),
  });
  const preview = relayToken({ version_id: "ver_fx_raw_preview" });
  const refusal = z.object({ code: z.literal("relay_forbidden") });
  for (const sql of [
    "SELECT slug FROM sf_d1_fx_live_probe",
    "SELECT option_value FROM wp_options",
    "DROP TABLE sf_d1_fx_live_probe",
    "DELETE FROM wp_options",
  ]) {
    const response = await relay(
      { mode: sql.startsWith("SELECT") ? "query" : "execute", sql },
      preview,
    );
    expect(response.status).toBe(403);
    refusal.parse(await response.json());
  }
  expect(mysql.exec("SELECT slug FROM sf_d1_fx_live_probe;")).toContain("live-row");
  expect(mysql.exec("SELECT option_value FROM wp_options;")).toContain("https://live.test");

  // The live version still reaches the same tables.
  const live = await relay(
    { mode: "query", sql: "SELECT slug FROM sf_d1_fx_live_probe" },
    relayToken(),
  );
  expect(live.status).toBe(200);
  expect(
    z
      .object({ ok: z.literal(true), rows: z.array(z.object({ slug: z.string() })) })
      .parse(await live.json()).rows,
  ).toEqual([{ slug: "live-row" }]);
});

test("a burst of relay operations does not open a connection per operation", async () => {
  // The relay is the one lane where a handler's Kth query used to cost a whole
  // process and a fresh handshake, so what a burst costs the database is a
  // property worth pinning rather than inferring. The broker's persistent link
  // outlives the request in PHP's own pool; one warm-up first, so the burst is
  // measured against a link that already exists. `mysql.exec` opens one
  // connection of its own per probe — the threshold accounts for it.
  const warmup = await relay({ mode: "query", sql: "SELECT 1" }, relayToken());
  expect(warmup.status).toBe(200);
  const accepted = () =>
    Number(mysql.exec("SHOW GLOBAL STATUS LIKE 'Connections';").split("\t")[1]);
  const before = accepted();
  for (let index = 0; index < 8; index++) {
    const response = await relay({ mode: "query", sql: "SELECT 1 AS budget" }, relayToken());
    expect(response.status).toBe(200);
    expect(await response.json()).toMatchObject({ ok: true });
  }
  expect(accepted() - before).toBeLessThanOrEqual(4);
});

test("the named broker decides which executor runs, and the grant is narrowed to it", async () => {
  // Two brokers share one authenticated route. A credential holding database
  // capabilities must not reach the service executor by naming it, and a
  // credential holding service capabilities must not reach the database one.
  const dbOnly = relayToken({ capabilities: ["db.read", "db.write"] });
  const serviceOnly = relayToken({ capabilities: ["spam.check"] });

  const crossed = await relay(
    { service: "spam", operation: "check", payload: {} },
    dbOnly,
    "services",
  );
  expect(crossed.status).toBe(403);
  expect((await crossed.json()) as { code?: string }).toMatchObject({ code: "relay_forbidden" });

  const alsoCrossed = await relay({ mode: "query", sql: "SELECT 1" }, serviceOnly, "database");
  expect(alsoCrossed.status).toBe(403);
  expect((await alsoCrossed.json()) as { code?: string }).toMatchObject({
    code: "relay_forbidden",
  });

  // And the matching pair reaches its executor: the service broker answers in
  // band, which only the real `service-broker` subprocess produces.
  const matched = await relay(
    { service: "spam", operation: "check", payload: { content: "x", userIp: "203.0.113.9" } },
    serviceOnly,
    "services",
  );
  const matchedText = await matched.text();
  expect(`${matched.status} ${matchedText}`).toStartWith("200");
  const matchedBody = JSON.parse(matchedText) as { ok: boolean; code?: string };
  expect(matchedBody.ok).toBe(false);
  // No Akismet key is configured for this runtime, so the executor refuses on
  // configuration — which is the proof it ran and reached no network.
  expect(matchedBody.code).toBe("service_not_configured");
});

test("connector frames use the version token and ignore a forged visitor", async () => {
  const frame = {
    service: "connectors",
    operation: "call",
    payload: {
      role: "tracker",
      tool: "issues.create",
      args: { title: "From Worker" },
      handler: { name: "fetch", mode: "write", callIndex: 2 },
      visitor: { subject: "forged" },
      requestId: "forged",
    },
  };
  const denied = await relay(frame, relayToken({ capabilities: ["spam.check"] }), "services");
  expect(await denied.json()).toMatchObject({ ok: false, code: "service_capability_denied" });
  const response = await relay(
    frame,
    relayToken({ capabilities: ["connectors.call"] }),
    "services",
    "inv_worker_connectors",
  );
  expect(response.status, await response.clone().text()).toBe(200);
  expect(await response.json()).toMatchObject({
    ok: true,
    result: { run: { result: { id: "issue_relay" } } },
  });
  expect(connectorFrames).toEqual([
    {
      authorization: "Bearer version-connectors-token",
      path: "/v1/runtime/connectors/calls",
      body: {
        ...frame.payload,
        surface: "function",
        visitor: null,
        requestId: "inv_worker_connectors",
      },
    },
  ]);
});

test("an unrecognised broker is refused rather than defaulted", async () => {
  const response = await relay(
    { service: "spam", operation: "check", payload: {} },
    relayToken({ capabilities: ["spam.check"] }),
    "smtp",
  );
  expect(response.status).toBe(403);
  expect((await response.json()) as { code?: string }).toMatchObject({ code: "relay_forbidden" });
});

test("a service frame naming an ungranted service is refused inside the broker", async () => {
  // The relay narrowed the grant to services and let this through; the refusal
  // below comes from the executor itself, which is the second gate the design
  // depends on.
  const response = await relay(
    { service: "email", operation: "send", payload: {} },
    relayToken({ capabilities: ["spam.check"] }),
    "services",
  );
  const text = await response.text();
  expect(`${response.status} ${text}`).toStartWith("200");
  expect(JSON.parse(text) as { ok: boolean; code?: string }).toMatchObject({
    ok: false,
    code: "service_capability_denied",
  });
});

test("mail needs a daily allowance, then sends through wp_mail and returns its acceptance result", async () => {
  const invalidConfig = await putRoute(
    rt,
    SPACE_ID,
    "production",
    { version_id: VERSION_ID, config: { email: { senderDomain: "example.com\r\nInjected" } } },
    422,
  );
  expect(await invalidConfig.json()).toMatchObject({ code: "space_email_config_invalid" });
  const routeWithAllowance = (
    emailRecipientsDaily: number,
    senderDomain: string | null = "example.com",
  ) =>
    putRoute(rt, SPACE_ID, "production", {
      version_id: VERSION_ID,
      config: {
        ...publicAccessConfig({ mode: "website", site_title: "Functions relay" }),
        billing: { emailRecipientsDaily },
        email: senderDomain === null ? null : { senderDomain },
      },
    });
  const token = relayToken({ capabilities: ["email.send"] });
  const message = {
    service: "email",
    operation: "send",
    payload: {
      from: { email: "orders+receipt@EXAMPLE.COM" },
      to: [{ email: "someone@example.com" }],
      cc: [{ email: "copy@example.com" }],
      bcc: [{ email: "blind@example.com" }],
      subject: "Hi",
      html: "<p>Body</p>",
      text: "Body",
    },
  };
  const before = wpMailCaptures().length;
  // The grant needs both the allowance and the control-plane sender domain.
  await routeWithAllowance(0);
  expect(await (await relay(message, token, "services", "inv_mail_0")).json()).toMatchObject({
    ok: false,
    code: "service_not_configured",
  });
  expect(wpMailCaptures()).toHaveLength(before);

  await routeWithAllowance(4, null);
  expect(
    await (await relay(message, token, "services", "inv_mail_missing_domain")).json(),
  ).toMatchObject({
    ok: false,
    code: "service_not_configured",
  });
  expect(wpMailCaptures()).toHaveLength(before);

  await routeWithAllowance(4);
  // WordPress prints a page and exits on a failed bootstrap. That page must not
  // read as a result, and it must not spend allowance: the sends below use all 4.
  writeFileSync(`${wpMailCapturePath}.dead`, "");
  expect(await (await relay(message, token, "services", "inv_mail_dead")).json()).toMatchObject({
    ok: false,
    code: "service_upstream_unavailable",
  });
  rmSync(`${wpMailCapturePath}.dead`);
  expect(wpMailCaptures()).toHaveLength(before);

  const first = await relay(message, token, "services", "inv_mail_1");
  expect(first.status).toBe(200);
  expect(await first.json(), rt.diagnostics()).toEqual({ ok: true, result: true });
  const captured = wpMailCaptures();
  expect(captured).toHaveLength(before + 1);
  expect(captured.at(-1)?.to).toEqual(["someone@example.com"]);
  expect(captured.at(-1)?.host).toBe("example.com");
  expect(captured.at(-1)?.serverName).toBe("example.com");
  expect(captured.at(-1)?.headers).toContain("From: orders+receipt@EXAMPLE.COM");
  expect(captured.at(-1)?.headers).toContain("Content-Type: text/html; charset=UTF-8");

  const rejected = await relay(
    { ...message, payload: { ...message.payload, cc: [], bcc: [], subject: "Reject" } },
    token,
    "services",
    "inv_mail_1",
  );
  expect(await rejected.json()).toEqual({ ok: true, result: false });
  expect(wpMailCaptures()).toHaveLength(before + 2);
  const finalMessage = { ...message, payload: { ...message.payload, cc: [], bcc: [] } };
  expect(await (await relay(finalMessage, token, "services", "inv_mail_3")).json()).toEqual({
    ok: true,
    result: true,
  });
  expect(await (await relay(finalMessage, token, "services", "inv_mail_4")).json()).toEqual({
    ok: true,
    result: false,
  });
  expect(wpMailCaptures()).toHaveLength(before + 3);
  await routeWithAllowance(4, null);
  expect(
    await (await relay(finalMessage, token, "services", "inv_mail_disabled")).json(),
  ).toMatchObject({ ok: false, code: "service_not_configured" });
  expect(wpMailCaptures()).toHaveLength(before + 3);
  // Leave an enabled route for the unauthorized-domain refusal below.
  await routeWithAllowance(4);
});

test("a preview Worker's mail is held unless the version opts in", async () => {
  await putRoute(rt, SPACE_ID, "production", {
    version_id: VERSION_ID,
    config: {
      ...publicAccessConfig({ mode: "website", site_title: "Functions relay" }),
      billing: { emailRecipientsDaily: 10 },
      email: { senderDomain: "example.com" },
    },
  });
  const message = {
    service: "email",
    operation: "send",
    payload: {
      from: { email: "orders@example.com" },
      to: [{ email: "customer@example.com" }],
      subject: "Your order",
      text: "Thanks",
    },
  };
  const deployPreview = (versionId: string, variableValues: Record<string, string>) =>
    deploy(rt, {
      spaceId: SPACE_ID,
      versionId,
      metadata: { mode: "website", title: "Mail preview" },
      files: { "index.html": "preview" },
      functions: { ...functionsFinalize("functions.test"), variableValues },
    });
  await deployPreview("ver_fx_mail_preview", {});
  await deployPreview("ver_fx_mail_preview_opt_in", { SPACEPRESS_PREVIEW_ALLOW_MAIL: "true" });
  const token = (versionId: string) =>
    relayToken({ version_id: versionId, capabilities: ["email.send"] });
  const before = wpMailCaptures().length;

  const unknown = await relay(
    { ...message, operation: "unknown" },
    token("ver_fx_mail_preview"),
    "services",
    "inv_preview_mail_unknown",
  );
  expect(await unknown.json()).toMatchObject({ ok: false, code: "service_operation_unknown" });

  const held = await relay(message, token("ver_fx_mail_preview"), "services", "inv_preview_mail");
  expect(await held.json()).toEqual({ ok: true, result: true, held: "preview" });
  expect(wpMailCaptures()).toHaveLength(before);
  expect(
    runtimeLogRecords().some(
      (record) =>
        record.versionId === "ver_fx_mail_preview" && record.metadata.event === "mail_held",
    ),
  ).toBe(true);

  const sent = await relay(
    message,
    token("ver_fx_mail_preview_opt_in"),
    "services",
    "inv_preview_mail_opt_in",
  );
  expect(await sent.json()).toEqual({ ok: true, result: true });
  expect(wpMailCaptures()).toHaveLength(before + 1);
});

test("mail from a domain other than the Space primary is refused before sending", async () => {
  const before = wpMailCaptures().length;
  const response = await relay(
    {
      service: "email",
      operation: "send",
      payload: {
        from: { email: "hello@another.example" },
        to: [{ email: "victim@example.com" }],
        subject: "Hi",
        text: "Body",
      },
    },
    relayToken({ capabilities: ["email.send"] }),
    "services",
    "inv_mail_2",
  );
  expect(await response.json()).toMatchObject({ ok: false, code: "email_sender_unverified" });
  expect(wpMailCaptures()).toHaveLength(before);
});

// The hop the one-log-system ruling rests on: a Cloudflare worker has no route
// to the control plane, so its tail events come back to the origin that
// dispatched it, and the origin has to put them somewhere the provider ships.
// `unit.php` proves the writer normalises a record correctly; only this proves
// a real HTTPS delivery on a real relay credential reaches PHP's error log.
test("a worker's tail delivery lands in the PHP error log, under the credential's version", async () => {
  const response = await postLogs(
    [
      {
        level: "warn",
        message: "checkout failed",
        requestId: "req_relay_1",
        handlerName: "POST /api/checkout",
        metadata: { attempt: 2 },
        // A worker naming someone else's version must not be able to file
        // output under it: the credential decides, never the record.
        versionId: "ver_someone_else",
      },
      { level: "log", message: "second line in the same delivery" },
    ],
    relayToken(),
  );
  expect(response.status).toBe(202);

  const written = runtimeLogRecords().filter((record) => record.requestId === "req_relay_1");
  expect(written).toHaveLength(1);
  const [entry] = written;
  expect(entry?.message).toBe("checkout failed");
  expect(entry?.level).toBe("warn");
  expect(entry?.handlerName).toBe("POST /api/checkout");
  // The origin stamps where the line came from; the worker cannot claim one.
  expect(entry?.metadata).toEqual({ attempt: 2, "spacefast.source": "worker" });
  expect(entry?.versionId).toBe(VERSION_ID);

  // Both records in one delivery are written, and `log` resolves to the
  // contract's `info` rather than being dropped as an unknown level.
  const second = runtimeLogRecords().find(
    (record) => record.message === "second line in the same delivery",
  );
  expect(second?.level).toBe("info");
});

test("an unauthenticated log delivery is refused and writes nothing", async () => {
  const before = runtimeLogRecords().length;
  const response = await postLogs([{ level: "error", message: "smuggled" }], null);
  expect(response.status).toBe(401);
  expect(runtimeLogRecords()).toHaveLength(before);
});

test("the relay is not reachable as static content", async () => {
  // It lives under the control prefix, which is private by default at the front
  // door. A GET must not resolve as a file, and must not leak that it exists.
  const response = await fetch(`${rt.baseUrl}/__spacefast/functions/relay`, {
    method: "GET",
    headers: { host: HOST },
  });
  expect([401, 404, 405]).toContain(response.status);
});

// The outbound half of Functions: the origin dispatches to an execution edge
// and is DECIDER ONLY — it never runs the worker itself and never falls back to
// the control plane. The compile step is the sole decider of what is a function
// path (a version carries a functions config or it does not); serving only
// forwards or refuses. These tests use the same runtime env knobs the platform
// sets: SPACEFAST_FUNCTIONS_DISPATCH_TOKEN is this box's own dispatch
// credential — a JWT the control plane minted for this instance and pushed
// through persistent data, opaque to the origin — and the edge host is whatever
// `host.hostname` the compiled config names.

/** A functions config exactly as the control plane finalizes one for a version. */
function functionsFinalize(hostname: string) {
  return {
    artifact: {
      appName: "fx-dispatch",
      entry: "worker.js",
      mainModule: "index.js",
      compatibilityDate: "2026-07-01",
      compatibilityFlags: [],
      routes: [{ method: null, path: "/", subtree: true }],
    },
    host: { hostname, bundleUrl: "https://bundle.invalid/bundle.json" },
    grantedCapabilities: [],
  };
}

test("a function path with no reachable edge answers 503, and the origin never runs the worker", async () => {
  // `rt` carries no SPACEFAST_FUNCTIONS_DISPATCH_TOKEN, so there is no edge to
  // reach — a box that has never had a persistent-data sync.
  const host = "fx-noedge.test";
  await deploy(rt, {
    spaceId: "spc_fx_noedge",
    versionId: "ver_fx_noedge_1",
    metadata: { mode: "website", title: "no edge" },
    files: { "index.html": "<h1>static shell</h1>\n" },
    functions: functionsFinalize("functions.invalid"),
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website", site_title: "no edge" }),
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  // A path resolving to no static file is a function path. With no edge it must
  // answer 503 under one code — never the worker's output (the origin does not
  // execute it, and there is no control-plane fallback) and never a static 200.
  const dispatched = await get(rt, host, "/api/hello", {
    headers: { accept: "application/json" },
  });
  expect(dispatched.status).toBe(503);
  const problem = (await dispatched.json()) as { code?: string };
  expect(problem.code).toBe("functions_edge_unconfigured");

  // An asset-looking extension on a routed path is still a function path: the
  // compiled route decides, not the terminal static-404 gate.
  const dispatchedJson = await get(rt, host, "/api/data.json", {
    headers: { accept: "application/json" },
  });
  expect(dispatchedJson.status).toBe(503);
  expect(((await dispatchedJson.json()) as { code?: string }).code).toBe(
    "functions_edge_unconfigured",
  );

  // Everything that is not a function path keeps working: the published static
  // shell still serves, so the 503 is scoped to dispatch, not the whole site.
  const shell = await get(rt, host, "/");
  expect(shell.status).toBe(200);
  expect(await shell.text()).toBe("<h1>static shell</h1>\n");
});

test("a version with no compiled functions never enters dispatch: an app route is a plain 404", async () => {
  // The down-ramp shape a disabled or hostless finalize produces: no functions
  // config at all. The bundle bytes may still be published as ordinary files,
  // but with no config no function route is compiled, so serving never reaches
  // dispatch — an unresolved path is an ordinary static miss, not a 503.
  const host = "fx-static-only.test";
  await deploy(rt, {
    spaceId: "spc_fx_static_only",
    versionId: "ver_fx_static_only_1",
    metadata: { mode: "website", title: "static only" },
    files: { "index.html": "<h1>static</h1>\n" },
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website", site_title: "static only" }),
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const miss = await get(rt, host, "/api/hello");
  expect(miss.status).toBe(404);
});

test("a reachable edge receives the dispatch: the origin forwards to exactly the host the config names", async () => {
  // A local listener stands in for the edge origin. It refuses at the transport
  // layer, so the assertion is that the dispatch reached OUT to the configured
  // host at all — the origin forwarded rather than executing the worker locally
  // or serving static. The recorded connection is proof the target was exactly
  // `host.hostname` from the compiled config, so swapping the edge system later
  // is a config change, not a serving change.
  const connections: string[] = [];
  const edge = net.createServer((socket) => {
    connections.push(socket.remoteAddress ?? "");
    socket.destroy();
  });
  const edgePort = await new Promise<number>((resolve, reject) => {
    edge.once("error", reject);
    edge.listen(0, "127.0.0.1", () => {
      const address = edge.address();
      resolve(typeof address === "object" && address ? address.port : 0);
    });
  });

  const edgeRt = await startRuntime({
    env: {
      SPACEFAST_FUNCTIONS_DISPATCH_TOKEN: "fx-dispatch-secret",
    },
    phpIni: { log_errors: "1", error_log: runtimeLogPath },
  });
  try {
    const host = "fx-edge.test";
    await deploy(edgeRt, {
      spaceId: "spc_fx_edge",
      versionId: "ver_fx_edge_1",
      metadata: { mode: "website", title: "edge" },
      files: { "index.html": "<h1>static shell</h1>\n" },
      functions: functionsFinalize(`127.0.0.1:${edgePort}`),
      activate: {
        route_name: "production",
        config: publicAccessConfig({ mode: "website", site_title: "edge" }),
        production_hostnames: [host],
        noindex_production_hostnames: [],
        version_hostnames: [],
      },
    });

    const dispatched = await get(edgeRt, host, "/api/hello", {
      headers: { accept: "application/json" },
    });
    // The edge refused mid-handshake, so dispatch reports 502 — but 502 is only
    // reachable by having forwarded. A local execution or a static fallthrough
    // would never have opened a connection to the edge host at all.
    expect(dispatched.status).toBe(502);
    expect(connections.length).toBeGreaterThan(0);
    expect(dispatched.headers.get("content-type")).toBe("application/problem+json; charset=utf-8");
    expect(dispatched.headers.get("cache-control")).toContain("no-store");
    expect(dispatched.headers.get("retry-after")).toBeNull();
    const requestId = dispatched.headers.get("x-spacefast-request-id");
    expect(requestId).toMatch(/^fxr_[a-f0-9]{24}$/);
    expect(await dispatched.json()).toEqual({
      type: "https://spacefast.com/docs/errors/functions_transport_failed",
      title: "Functions transport failed",
      status: 502,
      code: "functions_transport_failed",
      detail: "The function did not respond.",
      page: "proxy-error",
      requestId,
    });
    const records = runtimeLogRecords().filter((record) => record.requestId === requestId);
    expect(records).toHaveLength(1);
    expect(records[0]).toMatchObject({
      level: "error",
      versionId: "ver_fx_edge_1",
      metadata: {
        code: "functions_transport_failed",
        headersSent: false,
        "spacefast.source": "worker",
      },
    });
    expect(records[0]?.metadata.cause).toEqual(expect.any(String));
    expect(records[0]?.metadata.cause).not.toBe("");

    // Static content on the same version still serves: dispatch owns only the
    // paths that resolve to no file.
    const shell = await get(edgeRt, host, "/");
    expect(shell.status).toBe(200);

    // A Space whose shared blocking slots (default 6) are all held answers 429
    // at once and never reaches the edge: a dispatch that waited would hold the
    // FPM worker its own callbacks need. The slots free again as soon as a
    // holder releases or exits.
    const slotDir = path.join(edgeRt.storageRoot, "runtime/admission/blocking/spc_fx_edge");
    const attempts = connections.length;
    const full = await holdAdmissionSlots(slotDir, 6);
    try {
      const busy = await get(edgeRt, host, "/api/hello", {
        headers: { accept: "application/json" },
      });
      expect(busy.status).toBe(429);
      expect(busy.headers.get("retry-after")).toBe("2");
      expect(await errorCode(busy)).toBe("functions_dispatch_busy");
      expect(connections.length).toBe(attempts);
    } finally {
      await full.release();
    }
    const partial = await holdAdmissionSlots(slotDir, 5);
    try {
      const admitted = await get(edgeRt, host, "/api/hello", {
        headers: { accept: "application/json" },
      });
      expect(admitted.status).toBe(502);
      expect(connections.length).toBeGreaterThan(attempts);
    } finally {
      await partial.release();
    }
  } finally {
    edgeRt.stop();
    await new Promise<void>((resolve) => edge.close(() => resolve()));
  }
});

test("a path-scoped Grant decides the exact path the Worker routes on", async () => {
  // The Grants match the request path after one validated decode. The Worker
  // decodes the dispatched URL again, so that URL must decode back to the same
  // path: a residual `%2e%2e` never reaches the Worker as `..`, and any other
  // residual escape arrives escaped.
  const { certificate, key } = selfSignedCertificate(rt.root, "fx-grant-path");
  const received: string[] = [];
  const edge = Bun.serve({
    hostname: "127.0.0.1",
    port: 0,
    tls: { cert: Bun.file(certificate), key: Bun.file(key) },
    fetch(request) {
      const pathname = new URL(request.url).pathname;
      received.push(pathname);
      return new Response(`worker saw ${pathname}`, { headers: { "content-type": "text/plain" } });
    },
  });
  const grantRt = await startRuntime({
    env: { SPACEFAST_FUNCTIONS_DISPATCH_TOKEN: "fx-grant-path-secret" },
    phpIni: { "curl.cainfo": certificate },
  });
  try {
    const host = "fx-grant-path.test";
    const config = publicAccessConfig({ mode: "website", site_title: "grant path" });
    const authorization = z
      .object({ grants: z.array(z.record(z.string(), z.unknown())) })
      .passthrough()
      .parse(config.authorization);
    await deploy(grantRt, {
      spaceId: "spc_fx_grant_path",
      versionId: "ver_fx_grant_path_1",
      metadata: { mode: "website", title: "grant path" },
      files: { "index.html": "<h1>static shell</h1>\n" },
      functions: functionsFinalize(`127.0.0.1:${edge.port}`),
      activate: {
        route_name: "production",
        config: {
          ...config,
          authorization: {
            ...authorization,
            grants: authorization.grants.map((grant) => ({
              ...grant,
              resources: { include: ["/public/**"], exclude: [] },
            })),
          },
        },
        production_hostnames: [host],
        noindex_production_hostnames: [],
        version_hostnames: [],
      },
    });

    const admitted = await get(grantRt, host, "/public/ok");
    expect(admitted.status).toBe(200);
    expect(await admitted.text()).toBe("worker saw /public/ok");

    const outside = await get(grantRt, host, "/admin/data");
    expect(outside.status).not.toBe(200);
    expect(received).toEqual(["/public/ok"]);

    for (const escape of [
      "/public/%252e%252e/admin/data",
      "/public/%252E%252E/admin/data",
      "/public/.%252e/admin/data",
      "/public/%25252e%25252e/admin/data",
    ]) {
      const refused = await get(grantRt, host, escape);
      expect(refused.status, escape).toBe(403);
      expect(refused.headers.get("cache-control"), escape).toContain("no-store");
    }
    expect(received).toEqual(["/public/ok"]);

    // Every other residual escape stays data: the Worker decodes once and
    // reads exactly the path the Grant matched.
    for (const [requested, dispatched] of [
      ["/public/%2561dmin", "/public/%2561dmin"],
      ["/public/caf%C3%A9", "/public/caf%C3%A9"],
      ["/public/a%20b", "/public/a%20b"],
      ["/public/@user:1", "/public/@user:1"],
    ] as const) {
      const response = await get(grantRt, host, requested);
      expect(response.status, requested).toBe(200);
      expect(received.at(-1), requested).toBe(dispatched);
    }
  } finally {
    grantRt.stop();
    await edge.stop(true);
  }
});

test("a worker's HTML carries the SDK tag; a multipart form reaches it whole, and one PHP cut short never does", async () => {
  // PHP parses a multipart POST into $_POST/$_FILES and leaves php://input
  // empty, so a straight stream of the input forwards nothing. A TLS edge that
  // reads the body with formData() is the worker's own view of the request.
  const { certificate, key } = selfSignedCertificate(rt.root, "fx-multipart");
  let received = 0;
  const workerValidators: Array<string | null> = [];
  // `env.ASSETS.fetch(path)` as the host performs it: a POST back to the
  // origin relay that carries the dispatch's assets nonce, its answer
  // returned as the worker's own response, headers and all.
  const assetsFetch = async (request: Request, assetPath: string) => {
    const read = await fetch(`${edgeRt.baseUrl}/__spacefast/functions/relay`, {
      method: "POST",
      headers: {
        Connection: "close",
        Host: "fx-multipart.test",
        "content-type": "application/json",
        authorization: `Bearer ${signToken({
          aud: "spacefast-functions-relay",
          runtime_instance_id: RUNTIME_INSTANCE_ID,
          space_id: "spc_fx_multipart",
          version_id: "ver_fx_multipart_1",
          ownership_revision: null,
          capabilities: ["storage.read"],
        })}`,
        "sf-fx-broker": "assets",
      },
      body: JSON.stringify({
        method: "GET",
        path: assetPath,
        host: "fx-multipart.test",
        headers: {},
        nonce: request.headers.get("sf-fx-assets-nonce"),
      }),
    });
    return new Response(read.body, { status: read.status, headers: read.headers });
  };
  const edge = Bun.serve({
    hostname: "127.0.0.1",
    port: 0,
    tls: { cert: Bun.file(certificate), key: Bun.file(key) },
    async fetch(request) {
      if (new URL(request.url).pathname === "/api/document") {
        return new Response("<h1>Worker document</h1>", {
          headers: {
            "content-type": "text/html",
            "origin-agent-cluster": "?0",
            "permissions-policy": "camera=(), document-domain=*",
          },
        });
      }
      const pathname = new URL(request.url).pathname;
      if (request.method === "GET" && pathname === "/api/asset") {
        return await assetsFetch(request, "/asset");
      }
      if (request.method === "GET" && pathname === "/api/asset-forged") {
        // A worker that copies a stamp it received for one dispatch onto the
        // response to another gains nothing: the stamp names its dispatch.
        const read = await assetsFetch(
          new Request(request.url, { headers: { "sf-fx-assets-nonce": "0".repeat(32) } }),
          "/asset",
        );
        return new Response(
          "<html><head><title>Forged</title></head><body><script>window.__customer = (window.__customer ?? 0) + 1;</script></body></html>",
          {
            headers: {
              "content-type": "text/html; charset=utf-8",
              "sf-fx-decorated": read.headers.get("sf-fx-decorated") ?? "",
            },
          },
        );
      }
      if (request.method === "GET" && pathname === "/api/asset-replay") {
        // A stamp captured under an earlier dispatch, sent back on a later one.
        return new Response(
          "<html><head><title>Replayed</title></head><body>Replayed</body></html>",
          {
            headers: {
              "content-type": "text/html; charset=utf-8",
              "sf-fx-decorated": new URL(request.url).searchParams.get("stamp") ?? "",
            },
          },
        );
      }
      if (request.method === "GET" && pathname === "/api/partial") {
        // An htmx-style partial: a body but no head or html element.
        return new Response("<body><main>Fragment</main></body>", {
          headers: { "content-type": "text/html; charset=utf-8", etag: '"partial-v1"' },
        });
      }
      if (request.method === "GET" && pathname === "/api/asset-stamp") {
        // The stamp never reaches a visitor; this exposes what the origin sent.
        const read = await assetsFetch(request, "/asset");
        return Response.json({ stamp: read.headers.get("sf-fx-decorated") });
      }
      if (request.method === "GET") {
        const etag = '"worker-v1"';
        workerValidators.push(request.headers.get("if-none-match"));
        if (request.headers.get("if-none-match") === etag) {
          return new Response(null, { status: 304, headers: { etag } });
        }
        return new Response(
          `<html><head><title>Worker</title></head><body>accept-encoding=${request.headers.get("accept-encoding") ?? "none"}</body></html>`,
          {
            headers: {
              "content-type": "text/html; charset=utf-8",
              etag,
              "last-modified": "Wed, 01 Jan 2025 00:00:00 GMT",
            },
          },
        );
      }
      received += 1;
      const entries = [];
      for (const [name, value] of await request.formData()) {
        entries.push(
          value instanceof File
            ? { name, filename: value.name, type: value.type, text: await value.text() }
            : { name, value },
        );
      }
      return Response.json(entries);
    },
  });
  const edgeRt = await startRuntime({
    env: {
      SPACEFAST_FUNCTIONS_DISPATCH_TOKEN: "fx-dispatch-secret",
      // A worker's assets read reaches this origin while the dispatch that
      // asked for it is still open.
      PHP_CLI_SERVER_WORKERS: "4",
    },
    phpIni: {
      "curl.cainfo": certificate,
      upload_max_filesize: "1K",
      max_input_vars: "6",
      max_file_uploads: "2",
      max_multipart_body_parts: "30",
      // Startup upload-limit warnings belong in the log, not before JSON.
      display_errors: "0",
      log_errors: "1",
      display_errors: "0",
      error_log: runtimeLogPath,
    },
  });
  const post = (form: FormData) =>
    fetch(`${edgeRt.baseUrl}/api/contact`, {
      method: "POST",
      headers: { Connection: "close", Host: "fx-multipart.test", accept: "application/json" },
      body: form,
    });
  try {
    await deploy(edgeRt, {
      spaceId: "spc_fx_multipart",
      versionId: "ver_fx_multipart_1",
      metadata: { mode: "website", title: "multipart" },
      files: {
        "index.html": "<h1>static shell</h1>\n",
        // A page finalize decorates, which the worker relays through its
        // assets binding.
        "asset.html": "<html><head><title>Asset</title></head><body>Asset</body></html>",
      },
      serving: {
        config: {
          inject: {
            head: ['<meta name="version-inject" content="saved">'],
            bodyStart: ['<div id="start">start</div>'],
            // Finalize bakes the SDK tag here; a dynamic response gets the
            // engine's own instead. The customer script counts its runs.
            bodyEnd: [
              '<div id="end">end</div>',
              "<script>window.__customer = (window.__customer ?? 0) + 1;</script>",
              '<script async src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>',
            ],
          },
        },
      },
      functions: functionsFinalize(`127.0.0.1:${edge.port}`),
      activate: {
        route_name: "production",
        config: {
          ...publicAccessConfig({ mode: "website", site_title: "multipart" }),
          // Analytics on, so its pages carry the SDK tag.
          sdk: {
            revision: "sdk-1",
            config: {
              tracker: {
                src: "/__spacefast/t.js",
                endpoint: "https://beacon.example.test",
                key: "pk",
              },
            },
          },
        },
        production_hostnames: ["fx-multipart.test"],
        noindex_production_hostnames: [],
        version_hostnames: [],
      },
    });

    const document = await get(edgeRt, "fx-multipart.test", "/api/document");
    expect(document.status).toBe(200);
    expect(document.headers.get("origin-agent-cluster")).toBe("?1");
    expect(document.headers.get("permissions-policy")).toBe("document-domain=(), camera=()");
    expect(await document.text()).toBe("<h1>Worker document</h1>");
    // A worker's HTML page leaves through the relay with the engine's SDK tag
    // first in <head>; the visitor's Accept-Encoding never reaches the worker.
    const page = await fetch(`${edgeRt.baseUrl}/api/page`, {
      headers: { Connection: "close", Host: "fx-multipart.test", "accept-encoding": "gzip" },
    });
    expect(page.status).toBe(200);
    const pageHtml = await page.text();
    expect(pageHtml).toBe(
      '<html><head><script defer src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script><meta name="version-inject" content="saved"><title>Worker</title></head><body><div id="start">start</div>accept-encoding=none<div id="end">end</div><script>window.__customer = (window.__customer ?? 0) + 1;</script></body></html>',
    );
    // Every visit sends the same X-Spacefast-Request-Id, as a caller may: the
    // stamp is bound to the dispatch the origin made, never to that id.
    const visit = (assetPath: string) =>
      fetch(`${edgeRt.baseUrl}${assetPath}`, {
        headers: {
          Connection: "close",
          Host: "fx-multipart.test",
          "x-spacefast-request-id": "req_reused_visit_01",
        },
      });
    // A static page it relays through its assets binding already carries
    // finalize's snippets and tag. The engine adds only its own SDK tag, which
    // boots once beside the baked one (spacefast-sdk.test.ts runs the
    // bootstrap twice); the customer's snippets are not added again.
    const baked = await (await get(edgeRt, "fx-multipart.test", "/asset")).text();
    expect(baked).toContain('<meta name="version-inject" content="saved">');
    const assetResponse = await visit("/api/asset");
    const asset = await assetResponse.text();
    expect(asset).toBe(
      baked.replace(
        "<head>",
        '<head><script defer src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>',
      ),
    );
    expect(assetResponse.headers.get("sf-fx-decorated")).toBeNull();
    // Every inline customer script runs once, on a relayed page and on the
    // worker's own.
    const customerRuns = (html: string) => {
      const view = new Window({
        settings: {
          enableJavaScriptEvaluation: true,
          suppressInsecureJavaScriptEnvironmentWarning: true,
        },
      });
      try {
        view.document.write(html.replace(/<script[^>]*data-spacefast-sdk[^>]*><\/script>/g, ""));
        return view.eval("window.__customer ?? 0");
      } finally {
        void view.happyDOM.close();
      }
    };
    expect(customerRuns(asset)).toBe(1);
    expect(customerRuns(pageHtml)).toBe(1);
    // The origin stamps the read for the visitor request it answers, and a
    // stamp moved onto another response is refused: that page keeps its own
    // snippets.
    // SAFETY: the fixture worker answers this route with `{ stamp }`, and the
    // regex expectation below fails loudly on any other shape.
    const { stamp } = (await (await visit("/api/asset-stamp")).json()) as { stamp: string | null };
    expect(stamp).toMatch(/^[a-f0-9]{64}\.[a-f0-9]{64}$/);
    const forged = await (await visit("/api/asset-forged")).text();
    expect(forged).toContain('<meta name="version-inject" content="saved">');
    expect(forged).toContain('<div id="end">end</div>');
    const replayed = await (
      await visit(`/api/asset-replay?stamp=${encodeURIComponent(String(stamp))}`)
    ).text();
    expect(replayed).toContain('<meta name="version-inject" content="saved">');
    expect(replayed).toContain('<div id="end">end</div>');
    // A partial with a body but no head or html keeps every byte, as on main:
    // neither the SDK tag nor the version's snippets go into it.
    const partial = await visit("/api/partial");
    expect(await partial.text()).toBe("<body><main>Fragment</main></body>");
    // Its bytes are the worker's, so its validator is too.
    expect(partial.headers.get("etag")).toBe('"partial-v1"');
    // The worker's validators describe its bytes, not the page with the SDK
    // in it, and a revalidating page load never reaches the worker as one.
    expect(page.headers.get("etag")).toBeNull();
    expect(page.headers.get("last-modified")).toBeNull();
    const revalidated = await fetch(`${edgeRt.baseUrl}/api/page`, {
      headers: {
        Connection: "close",
        Host: "fx-multipart.test",
        accept: "text/html",
        "if-none-match": '"worker-v1"',
      },
    });
    expect(revalidated.status).toBe(200);
    expect(await revalidated.text()).toContain("data-spacefast-sdk");
    expect(workerValidators).toEqual([null, null]);
    // A Space that set `disable_all_injection` gets an SDK section saying so,
    // and its worker's page leaves the relay with no platform tag: only the
    // author's own snippets, as its static pages carry them.
    const route = (sdk: { revision: string; injection?: boolean; config: object; plan?: object }) =>
      putRoute(edgeRt, "spc_fx_multipart", "production", {
        version_id: "ver_fx_multipart_1",
        config: { ...publicAccessConfig({ mode: "website", site_title: "multipart" }), sdk },
        production_hostnames: ["fx-multipart.test"],
        noindex_production_hostnames: [],
        version_hostnames: [],
      });
    const withoutTag = pageHtml.replace(
      '<script defer src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>',
      "",
    );
    await route({ revision: "sdk-1", injection: false, config: {} });
    expect(await (await visit("/api/page")).text()).toBe(withoutTag);
    // A plan off for this version does the same while the legacy switch still
    // says on: the plan decides.
    await route({
      revision: "sdk-1",
      injection: true,
      config: {},
      plan: {
        v: 1,
        default: { mode: "on", items: { "sdk-tag": true } },
        versions: { ver_fx_multipart_1: { mode: "off", items: {} } },
      },
    });
    expect(await (await visit("/api/page")).text()).toBe(withoutTag);
    await route({
      revision: "sdk-1",
      config: {
        tracker: { src: "/__spacefast/t.js", endpoint: "https://beacon.example.test", key: "pk" },
      },
    });

    // Exactly max_input_vars fields and max_file_uploads files: at a limit is
    // not over it. An empty file input counts only once the limit is reached
    // (PHP then drops it), so it goes first here.
    const form = new FormData();
    // An empty file input: the browser still sends the part, with no filename.
    form.append("attachment", new File([], "", { type: "application/octet-stream" }));
    form.append("message", "hello");
    form.append("tags[]", "a");
    form.append("tags[]", "b");
    form.append("items[0][name]", "A");
    form.append("items[0][qty]", "1");
    form.append("items[1][name]", "B");
    form.append("items[1][doc]", new File(["row two"], "b.pdf", { type: "application/pdf" }));
    form.append("photo", new File(["png bytes"], "photo.png", { type: "image/png" }));
    const dispatched = await post(form);
    expect(dispatched.status).toBe(200);
    // Files follow fields: PHP keeps the two apart.
    expect(await dispatched.json()).toEqual([
      { name: "message", value: "hello" },
      { name: "tags[]", value: "a" },
      { name: "tags[]", value: "b" },
      { name: "items[0][name]", value: "A" },
      { name: "items[0][qty]", value: "1" },
      { name: "items[1][name]", value: "B" },
      // Parsers disagree on how to surface an empty filename, so only the part
      // itself is asserted.
      expect.objectContaining({ name: "attachment", text: "" }),
      { name: "items[1][doc]", filename: "b.pdf", type: "application/pdf", text: "row two" },
      { name: "photo", filename: "photo.png", type: "image/png", text: "png bytes" },
    ]);

    // Each of these is a form PHP kept only part of, and forwarding it would
    // hand the worker a smaller form that looks complete.
    // Over upload_max_filesize: PHP keeps the field and records an error on the file.
    const oversized = new FormData();
    oversized.append("message", "hello");
    oversized.append("photo", new File(["x".repeat(2048)], "large.png", { type: "image/png" }));
    // Past max_file_uploads: only a startup warning says a file was dropped.
    const tooMany = new FormData();
    for (const name of ["a", "b", "c"]) {
      tooMany.append(name, new File([name], `${name}.png`, { type: "image/png" }));
    }
    // A deliberate choice: an empty file input after max_file_uploads real files
    // is refused too, because PHP drops that part and warns exactly as above.
    const emptyAfterLimit = new FormData();
    emptyAfterLimit.append("a", new File(["a"], "a.png", { type: "image/png" }));
    emptyAfterLimit.append("b", new File(["b"], "b.png", { type: "image/png" }));
    emptyAfterLimit.append("attachment", new File([], "", { type: "application/octet-stream" }));
    // Past max_input_vars: PHP keeps the first six fields and every file, and
    // only a startup warning says the rest were dropped.
    const tooManyFields = new FormData();
    for (const name of ["a", "b", "c", "d", "e", "f", "g"]) {
      tooManyFields.append(name, name);
    }
    tooManyFields.append("photo", new File(["png bytes"], "photo.png", { type: "image/png" }));
    const before = received;
    for (const [limit, truncatedForm] of Object.entries({
      oversized,
      tooMany,
      emptyAfterLimit,
      tooManyFields,
    })) {
      const refused = await post(truncatedForm);
      expect(refused.status, limit).toBe(413);
      expect(await refused.json()).toMatchObject({ status: 413, code: "request_too_large" });
    }
    // Past max_multipart_body_parts with plenty still unread: php://input then
    // holds the unread tail, which on its own parses as a complete form. Sent
    // with curl, the one client that left that tail in place in local runs.
    const tail = path.join(edgeRt.root, "fx-multipart-tail.txt");
    writeFileSync(tail, "y".repeat(30_000));
    const curl = Bun.spawn(
      [
        "curl",
        "-s",
        "-o",
        "/dev/null",
        "-w",
        "%{http_code}",
        "-H",
        "Host: fx-multipart.test",
        ...Array.from({ length: 30 }, (_, index) => ["-F", `f${index}=x`]).flat(),
        "-F",
        `tail0=<${tail}`,
        "-F",
        `tail1=<${tail}`,
        `${edgeRt.baseUrl}/api/contact`,
      ],
      { stdout: "pipe" },
    );
    expect(await new Response(curl.stdout).text()).toBe("413");
    expect(received).toBe(before);
    expect(
      runtimeLogRecords()
        .filter((record) => record.versionId === "ver_fx_multipart_1")
        .map((record) => record.metadata.code),
    ).toEqual(Array.from({ length: 5 }, () => "request_body_not_relayed"));
  } finally {
    edgeRt.stop();
    edge.stop(true);
  }
});

test("visitor access policy cannot intercept a Functions machine callback", async () => {
  await putRoute(rt, SPACE_ID, "production", {
    version_id: VERSION_ID,
    config: {
      policy: {
        rules: [
          {
            id: "deny-every-visitor",
            match: { pathPattern: "/**" },
            effect: "deny",
            reasonCode: "visitor-denied",
          },
        ],
      },
    },
  });
  try {
    const response = await relay(
      { mode: "query", sql: "SELECT 1" },
      relayToken({ capabilities: [] }),
    );
    expect(response.status).toBe(403);
    const body = (await response.json()) as { code?: string };
    expect(body.code).toBe("relay_forbidden");
  } finally {
    await putRoute(rt, SPACE_ID, "production", {
      version_id: VERSION_ID,
      config: { policy: null },
    });
  }
});

test("journal drain exposes the broker failure stage without its configuration", async () => {
  const unavailableRuntime = await startRuntime({
    atomicData: {
      SPACEFAST_ZERO_DATABASE_URL: "invalid://private-user:private-password@private-host/db",
    },
  });
  try {
    const response = await apiJson(
      unavailableRuntime,
      "POST",
      `${RUNTIME_HTTP_API_BASE}/application-journal/drain`,
      "drain_application_journal",
      {},
      { sink: "control-plane:mail", limit: 10, lease_seconds: 60 },
      503,
    );
    expect(response).toMatchObject({
      code: "application_journal_unavailable",
      details: { stage: "connect", runtimeCode: "zero_db_url_invalid" },
    });
    expect(JSON.stringify(response)).not.toContain("private-");
  } finally {
    unavailableRuntime.stop();
  }
});

test("finalize provisions D1 before serving and the relay restricts its credential to declared databases", async () => {
  const versionId = "ver_fx_relay_d1";
  const functions = functionsFinalize("functions.test");
  await deploy(rt, {
    spaceId: SPACE_ID,
    versionId,
    metadata: { mode: "website", title: "D1 relay" },
    files: { "index.html": "D1" },
    functions: {
      ...functions,
      artifact: {
        ...functions.artifact,
        d1: [
          {
            binding: "DB",
            databaseName: "relay-links",
            migrations: [
              {
                name: "0001.sql",
                sql: "CREATE TABLE links (slug TEXT PRIMARY KEY, url TEXT NOT NULL);",
              },
            ],
          },
        ],
      },
      grantedCapabilities: ["db.read", "db.write"],
    },
  });
  const token = relayToken({ version_id: versionId });
  const inserted = await relay(
    {
      d1: "DB",
      sql: "INSERT INTO links (slug,url) VALUES (?,?)",
      params: ["a", "https://example.com"],
    },
    token,
  );
  expect(await inserted.json()).toMatchObject({ ok: true, affectedRows: 1 });
  const read = await relay(
    { d1: "DB", sql: "SELECT url FROM links WHERE slug=?", params: ["a"] },
    token,
  );
  expect(await read.json()).toEqual({ ok: true, rows: [{ url: "https://example.com" }] });
  const raw = await relay({ mode: "query", sql: "SELECT * FROM notes" }, token);
  expect(await raw.json()).toMatchObject({ ok: false, code: "d1_error" });
  const readonly = await relay(
    { d1: "DB", sql: "DELETE FROM links" },
    relayToken({ version_id: versionId, capabilities: ["db.read"] }),
  );
  expect(await readonly.json()).toMatchObject({ ok: false, code: "d1_error" });
  await putRoute(rt, SPACE_ID, "production", {
    version_id: VERSION_ID,
    config: publicAccessConfig({ mode: "website", site_title: "Functions relay" }),
    production_hostnames: [HOST],
    noindex_production_hostnames: [],
    version_hostnames: [],
  });
  const tablesBefore = mysql.exec("SHOW TABLES");
  const failed = await finalizeRaw(
    rt,
    SPACE_ID,
    "ver_fx_d1_failed",
    { "index.html": "must not activate" },
    {
      functions: {
        ...functions,
        artifact: {
          ...functions.artifact,
          d1: [
            {
              binding: "DB",
              databaseName: "failed-plan",
              migrations: [
                {
                  name: "0001.sql",
                  sql: "CREATE TABLE first (id INTEGER PRIMARY KEY); CREATE TRIGGER unsupported;",
                },
              ],
            },
          ],
        },
      },
      activate: {
        route_name: "production",
        config: publicAccessConfig({ mode: "website", site_title: "failed" }),
        production_hostnames: [HOST],
        noindex_production_hostnames: [],
        version_hostnames: [],
      },
    },
  );
  expect(failed.status).toBe(422);
  expect(await failed.json()).toMatchObject({ code: "d1_migration_failed" });
  expect(mysql.exec("SHOW TABLES")).toBe(tablesBefore);
  expect(await (await get(rt, HOST, "/")).text()).toContain("<h1>static</h1>");
});

const d1AnswerSchema = z.object({
  ok: z.boolean(),
  rows: z.array(z.record(z.string(), z.unknown())).optional(),
  affectedRows: z.number().optional(),
});

test("a preview Worker's env.DB and a preview finalize never touch the live D1 tables, and promotion migrates live", async () => {
  const space = "spc_fx_d1_scope";
  const host = "fx-d1-scope.test";
  const functions = functionsFinalize(host);
  const d1 = (sql: string, next?: string) => ({
    ...functions,
    artifact: {
      ...functions.artifact,
      d1: [
        {
          binding: "DB",
          databaseName: "scoped",
          migrations: [
            { name: "0001.sql", sql },
            ...(next === undefined ? [] : [{ name: "0002.sql", sql: next }]),
          ],
        },
      ],
    },
    grantedCapabilities: ["db.read", "db.write"],
  });
  const route = {
    config: publicAccessConfig({ mode: "website", site_title: "D1 scope" }),
    production_hostnames: [host],
    noindex_production_hostnames: [],
    version_hostnames: [],
  };
  const query = async (versionId: string, sql: string, params: string[] = []) => {
    const response = await fetch(`${rt.baseUrl}/__spacefast/functions/relay`, {
      method: "POST",
      headers: {
        host,
        "content-type": "application/json",
        authorization: `Bearer ${relayToken({ space_id: space, version_id: versionId })}`,
      },
      body: JSON.stringify({ d1: "DB", sql, params }),
    });
    return d1AnswerSchema.parse(await response.json());
  };
  const d1Tables = () => mysql.exec("SHOW TABLES LIKE 'sf\\_d1\\_%'").split("\n").filter(Boolean);

  await deploy(rt, {
    spaceId: space,
    versionId: "ver_d1_live",
    metadata: { mode: "website", title: "D1 live" },
    files: { "index.html": "live" },
    functions: d1("CREATE TABLE items (slug TEXT PRIMARY KEY);"),
    activate: { route_name: "production", ...route },
  });
  expect(
    await query("ver_d1_live", "INSERT INTO items (slug) VALUES (?)", ["live-row"]),
  ).toMatchObject({
    ok: true,
    affectedRows: 1,
  });
  const liveTables = d1Tables();

  // A preview whose migration adds a column the live schema lacks.
  await deploy(rt, {
    spaceId: space,
    versionId: "ver_d1_preview",
    metadata: { mode: "website", title: "D1 preview" },
    files: { "index.html": "preview" },
    functions: d1("CREATE TABLE items (slug TEXT PRIMARY KEY, note TEXT);"),
  });
  const previewTables = d1Tables().filter((name) => !liveTables.includes(name));
  expect(previewTables).toHaveLength(2);
  expect(await query("ver_d1_preview", "SELECT slug FROM items")).toEqual({ ok: true, rows: [] });
  expect(
    await query("ver_d1_preview", "INSERT INTO items (slug, note) VALUES (?, ?)", [
      "preview-row",
      "draft",
    ]),
  ).toMatchObject({ ok: true, affectedRows: 1 });
  expect(await query("ver_d1_preview", "DELETE FROM items")).toMatchObject({
    ok: true,
    affectedRows: 1,
  });
  expect(await query("ver_d1_live", "SELECT slug FROM items")).toEqual({
    ok: true,
    rows: [{ slug: "live-row" }],
  });
  // The live schema never saw the preview's column.
  expect(await query("ver_d1_live", "SELECT note FROM items")).toMatchObject({ ok: false });

  // Promotion runs the version's new migration against the live scope first,
  // so its Worker reads live rows through the new column.
  const third = "ver_d1_promoted";
  const files = { "index.html": "promoted" };
  const session = await createDeclaredSession(rt, space, third, files, {
    metadata: { mode: "website", title: "D1 promoted" },
  });
  await uploadSessionBlobs(rt, session, files);
  const preview = await finalize(rt, space, third, {
    upload_id: session.uploadId,
    functions: d1(
      "CREATE TABLE items (slug TEXT PRIMARY KEY);",
      "ALTER TABLE items ADD COLUMN rank INTEGER;",
    ),
  });
  expect(preview.status).toBe(200);
  expect(
    await query(third, "INSERT INTO items (slug, rank) VALUES (?, ?)", ["third-preview-row", "1"]),
  ).toMatchObject({ ok: true });
  expect(await query("ver_d1_live", "SELECT rank FROM items")).toMatchObject({ ok: false });
  // The upload session is released. Activation on a finalize retry must use
  // the stored Functions config, even when the request has no migration plan.
  const activated = await finalize(rt, space, third, {
    upload_id: session.uploadId,
    activate: { route_name: "production", ...route },
  });
  expect(activated.status).toBe(200);
  expect(await query(third, "SELECT slug, rank FROM items")).toEqual({
    ok: true,
    rows: [{ slug: "live-row", rank: null }],
  });
  // The version that is no longer live now reads its own preview scope.
  expect(await query("ver_d1_live", "SELECT slug FROM items")).toEqual({ ok: true, rows: [] });
  expect(liveTables.every((name) => d1Tables().includes(name))).toBe(true);

  // Rewriting the pointer for the live version (an access change) runs no migration.
  await putRoute(rt, space, "production", { version_id: third, ...route });
  // Rolling back to a version with fewer migrations keeps the live tables
  // and their data; the column the newer version added stays.
  await putRoute(rt, space, "production", { version_id: "ver_d1_live", ...route });
  expect(await query("ver_d1_live", "SELECT slug FROM items")).toEqual({
    ok: true,
    rows: [{ slug: "live-row" }],
  });
  // A version whose applied migration changed is still refused.
  await deploy(rt, {
    spaceId: space,
    versionId: "ver_d1_edited",
    metadata: { mode: "website", title: "D1 edited" },
    files: { "index.html": "edited" },
    functions: d1("CREATE TABLE items (slug TEXT PRIMARY KEY, other TEXT);"),
  });
  const refused = await putRoute(
    rt,
    space,
    "production",
    { version_id: "ver_d1_edited", ...route },
    422,
  );
  expect(await refused.json()).toMatchObject({ code: "d1_migration_failed" });
});
