// An app's `sp/wp-hooks/wp_mail` handler can reword a message that WordPress
// sends on a SpacePress box, but never re-address it or attach box files.
import { afterAll, beforeAll, expect, test } from "bun:test";
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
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

const resultSchema = z.object({
  accepted: z.boolean().nullable(),
  sent: z
    .object({
      from: z.string(),
      to: z.array(z.string()),
      cc: z.array(z.string()),
      bcc: z.array(z.string()),
      subject: z.string(),
      body: z.string(),
      files: z.array(z.string()),
    })
    .nullable(),
});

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
  work = mkdtempSync(path.join(os.tmpdir(), "sf-wp-mail-guard-"));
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
  expect(send([])).toEqual({
    accepted: null,
    sent: { ...HOST_ENVELOPE, subject: "Your sign-in code", body: "Code: 123456" },
  });
});

test("app handlers at any priority they can compile to reword the message, keeping its envelope", () => {
  // The compiler accepts priorities with an absolute value below 1e9.
  expect(send([-999_999_999, 10, 999_999_999])).toEqual({
    accepted: null,
    sent: { ...HOST_ENVELOPE, subject: "Reworded", body: "Reworded body" },
  });
});

test("a handler that changes the envelope after the host restores it is refused", () => {
  // PHP_INT_MAX, registered after the bind: past what the compiler accepts.
  expect(send(["last"])).toEqual({ accepted: false, sent: null });
});

test("a nested send an app handler interrupts and catches leaves the caller's envelope alone", () => {
  expect(send([], true)).toEqual({
    accepted: null,
    sent: { ...HOST_ENVELOPE, subject: "Your sign-in code", body: "Code: 123456" },
  });
});
