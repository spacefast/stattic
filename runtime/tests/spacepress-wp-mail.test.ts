// An app's `sp/wp-hooks/wp_mail` handler can reword a message that WordPress
// sends on a SpacePress box, but never re-address it or attach box files.
import { afterAll, beforeAll, expect, test } from "bun:test";
import { mkdirSync, mkdtempSync, realpathSync, rmSync, writeFileSync } from "node:fs";
import os from "node:os";
import path from "node:path";

import { z } from "zod";

import { WORDPRESS_IMAGE } from "./zero-wordpress.ts";

const DRIVER = path.resolve(import.meta.dir, "fixtures/spacepress-wp-mail.php");
const SPACE = "spc_wp_mail_guard";
const VERSION = "ver_live";

let work: string;
let core: string;
let content: string;
let storage: string;
let secret: string;

const sentSchema = z
  .object({
    from: z.string(),
    fromName: z.string(),
    to: z.array(z.string()),
    cc: z.array(z.string()),
    bcc: z.array(z.string()),
    subject: z.string(),
    body: z.string(),
    altBody: z.string(),
    timeout: z.number(),
    smtpTimelimit: z.number().nullable(),
    smtpBounded: z.boolean(),
    files: z.array(z.string()),
    host: z.string().nullable(),
    serverName: z.string().nullable(),
    https: z.string().nullable(),
  })
  .nullable();

const resultSchema = z.object({
  accepted: z.boolean().nullable(),
  sent: sentSchema,
});

const transportResultSchema = z.object({
  accepted: z.boolean().nullable(),
  error: z.string().nullable(),
  nestedAccepted: z.boolean().nullable(),
  nestedError: z.string().nullable(),
  lockFreeDuringTransport: z.boolean().nullable(),
  expiredDeadlineRefused: z.boolean().nullable(),
  expiredClientSendRefused: z.boolean().nullable(),
  activeClientSendBounded: z.boolean().nullable(),
  smtpRestoredAfter: z.boolean(),
  sent: sentSchema,
  hostAfter: z.string().nullable(),
  serverNameAfter: z.string().nullable(),
  httpsAfter: z.string().nullable(),
  usage: z.object({ day: z.string(), recipients: z.number() }).nullable(),
});

type MailAddressInput = { email: string; name?: string };
type MailMessageInput = {
  from?: MailAddressInput;
  to: MailAddressInput[];
  cc?: MailAddressInput[];
  bcc?: MailAddressInput[];
  replyTo?: MailAddressInput;
  subject: string;
  text?: string;
  html?: string;
  headers?: Record<string, string>;
};
type MailOverlayInput = {
  billing?: { emailRecipientsDaily?: number };
  email?: { senderDomain: string } | null;
};

type MailTransportInput = {
  message: MailMessageInput;
  overlay?: MailOverlayInput | null;
  rejectSend: boolean;
  busySlots: boolean;
  reentrantMessage?: MailMessageInput;
  probeUsageLock?: boolean;
  concurrentAddRecipients?: number;
};

function sendTransport(input: {
  message: MailMessageInput;
  overlay?: MailOverlayInput | null;
  handlers?: (number | "last")[];
  rejectSend?: boolean;
  busySlots?: boolean;
  reentrantMessage?: MailMessageInput;
  probeUsageLock?: boolean;
  concurrentAddRecipients?: number;
  space?: string;
}) {
  const space = input.space ?? SPACE;
  const routes = path.join(storage, "spaces", space, "routes");
  mkdirSync(routes, { recursive: true });
  writeFileSync(
    path.join(routes, "production.json"),
    JSON.stringify({ space_id: space, route_name: "production", version_id: VERSION }),
  );
  const transport: MailTransportInput = {
    message: input.message,
    rejectSend: input.rejectSend ?? false,
    busySlots: input.busySlots ?? false,
  };
  if (input.overlay !== undefined) {
    transport.overlay = input.overlay;
  }
  if (input.reentrantMessage !== undefined) {
    transport.reentrantMessage = input.reentrantMessage;
  }
  if (input.probeUsageLock !== undefined) {
    transport.probeUsageLock = input.probeUsageLock;
  }
  if (input.concurrentAddRecipients !== undefined) {
    transport.concurrentAddRecipients = input.concurrentAddRecipients;
  }
  const proc = Bun.spawnSync({
    cmd: [
      "php",
      DRIVER,
      JSON.stringify({
        core,
        content,
        storage,
        space,
        version: VERSION,
        secret,
        handlers: input.handlers ?? [],
        nested: false,
        transport,
      }),
    ],
    stdout: "pipe",
    stderr: "pipe",
  });
  const stdout = proc.stdout.toString();
  if (proc.exitCode !== 0) throw new Error(`${proc.stderr.toString()}\n${stdout}`);
  return transportResultSchema.parse(JSON.parse(stdout.trim().split("\n").pop() ?? "null"));
}

function send(handlers: (number | "last")[], nested = false) {
  const proc = Bun.spawnSync({
    cmd: [
      "php",
      DRIVER,
      JSON.stringify({
        core,
        content,
        storage,
        space: SPACE,
        version: VERSION,
        secret,
        handlers,
        nested,
      }),
    ],
    stdout: "pipe",
    stderr: "pipe",
  });
  const stdout = proc.stdout.toString();
  if (proc.exitCode !== 0) throw new Error(`${proc.stderr.toString()}\n${stdout}`);
  return resultSchema.parse(JSON.parse(stdout.trim().split("\n").pop() ?? "null"));
}

beforeAll(() => {
  work = realpathSync(mkdtempSync(path.join(os.tmpdir(), "sf-wp-mail-guard-")));
  core = path.join(work, "core");
  // Engine paths must sit under a `.stattic/storage` private root.
  storage = path.join(work, ".stattic", "storage");
  mkdirSync(core, { recursive: true });
  const extract = Bun.spawnSync({
    cmd: [
      "docker",
      "run",
      "--rm",
      "--entrypoint",
      "tar",
      WORDPRESS_IMAGE,
      "-C",
      "/usr/src/wordpress",
      "-cf",
      "-",
      "wp-includes",
      "wp-settings.php",
    ],
    stdout: "pipe",
    stderr: "pipe",
  });
  if (extract.exitCode !== 0) throw new Error(extract.stderr.toString());
  const untar = Bun.spawnSync({ cmd: ["tar", "-xf", "-", "-C", core], stdin: extract.stdout });
  if (untar.exitCode !== 0) throw new Error(untar.stderr.toString());
  content = path.join(work, "wp-content");
  mkdirSync(content, { recursive: true });
  // A database drop-in that answers every query empty: mail needs no rows.
  writeFileSync(
    path.join(content, "db.php"),
    `<?php
require_once ABSPATH . WPINC . '/class-wpdb.php';
$GLOBALS['wpdb'] = new class extends wpdb {
    public function __construct() { $this->ready = true; $this->charset = 'utf8mb4'; }
    public function db_connect($allow_bail = true) { return true; }
    public function check_connection($allow_bail = true) { return true; }
    public function query($query) { $this->last_result = []; return 0; }
    public function db_version() { return '8.4'; }
    public function db_server_info() { return '8.4'; }
    public function has_cap($cap) { return true; }
};
`,
  );
  // A file only the host should read, like the private root's keys.
  mkdirSync(path.join(storage, "runtime"), { recursive: true });
  secret = path.join(storage, "runtime", "space-mail-key.json");
  writeFileSync(secret, '{"key":"host-only"}');
  const routes = path.join(storage, "spaces", SPACE, "routes");
  mkdirSync(routes, { recursive: true });
  writeFileSync(
    path.join(routes, "production.json"),
    JSON.stringify({ space_id: SPACE, route_name: "production", version_id: VERSION }),
  );
}, 120_000);

afterAll(() => {
  if (work) rmSync(work, { recursive: true, force: true });
});

const HOST_ENVELOPE = {
  from: "hello@space.example.test",
  to: ["visitor@example.test"],
  cc: [],
  bcc: [],
  files: [],
};

test("without an app handler, the caller's message goes out as given", () => {
  expect(send([])).toMatchObject({
    accepted: null,
    sent: { ...HOST_ENVELOPE, subject: "Your sign-in code", body: "Code: 123456" },
  });
});

test("app handlers at any priority they can compile to reword the message, keeping its envelope", () => {
  // The compiler accepts priorities with an absolute value below 1e9.
  expect(send([-999_999_999, 10, 999_999_999])).toMatchObject({
    accepted: null,
    sent: { ...HOST_ENVELOPE, subject: "Reworded", body: "Reworded body" },
  });
});

test("a handler that changes the envelope after the host restores it is refused", () => {
  // PHP_INT_MAX, registered after the bind: past what the compiler accepts.
  expect(send(["last"])).toEqual({ accepted: false, sent: null });
});

test("a nested send an app handler interrupts and catches leaves the caller's envelope alone", () => {
  expect(send([], true)).toMatchObject({
    accepted: null,
    sent: { ...HOST_ENVELOPE, subject: "Your sign-in code", body: "Code: 123456" },
  });
});

test("sp_mail_transport delivers in-process with domain scoping, quota tracking, slot limits, and envelope guard", () => {
  const space = "spc_wp_mail_inprocess";
  const overlay = {
    billing: { emailRecipientsDaily: 3 },
    email: { senderDomain: "mail.example.test" },
  };
  const message = {
    from: { email: "noreply@mail.example.test" },
    to: [{ email: "first@example.test" }, { email: "second@example.test" }],
    subject: "Welcome",
    html: "<p>Hello</p>",
    text: "Hello",
  };

  // Valid send delivers in-process without service-broker, scopes HTTP_HOST during
  // wp_mail and restores it afterward, sets FromName/AltBody/Timeout, and meters recipients.
  const first = sendTransport({ space, overlay, message, handlers: [10] });
  expect(first.error).toBeNull();
  expect(first.accepted).toBe(true);
  expect(first.sent).toMatchObject({
    from: "noreply@mail.example.test",
    fromName: "mail.example.test",
    to: ["first@example.test", "second@example.test"],
    cc: [],
    bcc: [],
    altBody: "Hello",
    timeout: 10,
    smtpTimelimit: 10,
    smtpBounded: true,
    files: [],
    host: "mail.example.test",
    serverName: "mail.example.test",
    https: "on",
  });
  expect(first.expiredDeadlineRefused).toBe(true);
  expect(first.expiredClientSendRefused).toBe(true);
  expect(first.activeClientSendBounded).toBe(true);
  expect(first.smtpRestoredAfter).toBe(true);
  expect(first.hostAfter).toBe("mail.invalid");
  expect(first.serverNameAfter).toBeNull();
  expect(first.httpsAfter).toBeNull();
  expect(first.usage?.recipients).toBe(2);

  // Exceeding the remaining daily allowance (2 + 2 > 3) returns false without calling wp_mail.
  const overLimit = sendTransport({ space, overlay, message });
  expect(overLimit.error).toBeNull();
  expect(overLimit.accepted).toBe(false);
  expect(overLimit.sent).toBeNull();
  expect(overLimit.usage?.recipients).toBe(2);

  // A transport rejection refunds the reserved allowance.
  const rejected = sendTransport({
    space,
    overlay,
    rejectSend: true,
    message: { ...message, to: [{ email: "third@example.test" }] },
  });
  expect(rejected.error).toBeNull();
  expect(rejected.accepted).toBe(false);
  expect(rejected.sent?.to).toEqual(["third@example.test"]);
  expect(rejected.usage?.recipients).toBe(2);

  // Holding all 4 box send slots refuses with service_upstream_unavailable before metering.
  const busy = sendTransport({
    space,
    overlay,
    busySlots: true,
    message: { ...message, to: [{ email: "third@example.test" }] },
  });
  expect(busy.error).toBe("Space mail refused: service_upstream_unavailable");
  expect(busy.sent).toBeNull();
  expect(busy.usage?.recipients).toBe(2);

  // Unverified sender domain and missing email config fail closed.
  const wrongDomain = sendTransport({
    space,
    overlay,
    message: { ...message, from: { email: "spoof@other.example" } },
  });
  expect(wrongDomain.error).toBe("Space mail refused: email_sender_unverified");
  expect(wrongDomain.sent).toBeNull();

  const unconfigured = sendTransport({
    space,
    overlay: { billing: { emailRecipientsDaily: 0 }, email: null },
    message,
  });
  expect(unconfigured.error).toBe("Space mail refused: service_not_configured");
  expect(unconfigured.sent).toBeNull();
});

test("reentrant sp_mail_transport inside wp_mail is refused without bypassing or clobbering quota", () => {
  const space = "spc_wp_mail_reentrant";
  const overlay = {
    billing: { emailRecipientsDaily: 5 },
    email: { senderDomain: "mail.example.test" },
  };
  const outer = {
    from: { email: "noreply@mail.example.test" },
    to: [{ email: "outer-a@example.test" }, { email: "outer-b@example.test" }],
    subject: "Outer",
    text: "Outer body",
  };
  const nested = {
    from: { email: "noreply@mail.example.test" },
    to: [{ email: "nested@example.test" }],
    subject: "Nested",
    text: "Nested body",
  };

  // Nested sp_mail_transport inside a wp_mail filter is refused; outer send still succeeds
  // and meters only its own recipients.
  const accepted = sendTransport({
    space,
    overlay,
    message: outer,
    reentrantMessage: nested,
  });
  expect(accepted.error).toBeNull();
  expect(accepted.accepted).toBe(true);
  expect(accepted.nestedAccepted).toBeNull();
  expect(accepted.nestedError).toBe("Space mail refused: reentrant_send");
  expect(accepted.sent?.to).toEqual(["outer-a@example.test", "outer-b@example.test"]);
  expect(accepted.hostAfter).toBe("mail.invalid");
  expect(accepted.usage?.recipients).toBe(2);

  // When the outer send is rejected while a concurrent worker reserves +1 recipient,
  // email-usage.lock is not held during wp_mail I/O and the atomic refund subtracts only
  // the rejected send's reservation rather than overwriting with stale pre-call usage.
  const rejected = sendTransport({
    space,
    overlay,
    message: outer,
    reentrantMessage: nested,
    rejectSend: true,
    probeUsageLock: true,
    concurrentAddRecipients: 1,
  });
  expect(rejected.error).toBeNull();
  expect(rejected.accepted).toBe(false);
  expect(rejected.nestedError).toBe("Space mail refused: reentrant_send");
  expect(rejected.lockFreeDuringTransport).toBe(true);
  expect(rejected.hostAfter).toBe("mail.invalid");
  // Started at 2 -> reserved +2 (4) -> concurrent worker added +1 (5) -> outer rejected (-2) => 3.
  expect(rejected.usage?.recipients).toBe(3);

  // Unreadable/corrupt usage file fails cleanly with an exception instead of hard-exiting.
  const usageFile = path.join(storage, "spaces", space, "email-usage.json");
  writeFileSync(usageFile, "{corrupt");
  const storageFailure = sendTransport({
    space,
    overlay,
    message: { ...outer, to: [{ email: "after-corrupt@example.test" }] },
  });
  expect(storageFailure.error).toBe("Space mail refused: service_upstream_unavailable");
  expect(storageFailure.accepted).toBeNull();
  expect(storageFailure.sent).toBeNull();
  expect(storageFailure.hostAfter).toBe("mail.invalid");
});
