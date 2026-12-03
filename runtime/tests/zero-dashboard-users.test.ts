// The Zero 0.8 dashboard's user filters on real WordPress and MariaDB, loaded
// as the engine installs them on every box. They match e-mail, names and
// registration date, which core hides from callers without `list_users`, so
// for those callers they change nothing. Credentials are intentionally
// disposable and used only by this isolated stack.
//
// REQUIRES: docker for the database and WordPress images, and a PHP built with
// mysqli.
import { expect, test } from "bun:test";
import { mkdtempSync, rmSync, writeFileSync } from "node:fs";
import os from "node:os";
import path from "node:path";

import { z } from "zod";

import { startRuntime } from "./harness.ts";
import { MYSQL_SETUP_TIMEOUT_MS, startMysqlContainer } from "./mysql-container.ts";
import { installWordpress } from "./zero-wordpress.ts";

const FILTERS = {
  none: {},
  email_search: { email_search: "alice" },
  email_search_not: { email_search_not: "alice" },
  name_search: { name_search: "Alice" },
  name_search_not: { name_search_not: "Alice" },
  registered_after: { registered_after: "2999-01-01" },
  registered_before: { registered_before: "2000-01-01" },
} as const;

// Each caller's user ID (0 for an anonymous visitor) and the logins each
// filter returns for them, sorted.
const LISTS_SCRIPT = `<?php
$callers = json_decode( getenv( 'SF_CALLERS' ), true );
$filters = json_decode( getenv( 'SF_FILTERS' ), true );
$lists   = array();
foreach ( $callers as $caller => $user_id ) {
	wp_set_current_user( $user_id );
	foreach ( $filters as $name => $params ) {
		$request = new WP_REST_Request( 'GET', '/wp/v2/users' );
		$request->set_query_params( array_merge( array( 'per_page' => 100, 'context' => 'view' ), $params ) );
		$response = rest_do_request( $request );
		if ( 200 !== $response->get_status() ) {
			throw new RuntimeException( "$caller $name: " . wp_json_encode( $response->get_data() ) );
		}
		$logins = array_map( static fn( $user ) => get_userdata( $user['id'] )->user_login, $response->get_data() );
		sort( $logins );
		$lists[ $caller ][ $name ] = $logins;
	}
}
echo wp_json_encode( $lists );
`;

const listsSchema = z.record(z.string(), z.record(z.string(), z.array(z.string())));

test(
  "the dashboard's e-mail, name and registration filters narrow users only for callers who may list them",
  async () => {
    const work = mkdtempSync(path.join(os.tmpdir(), "sf-zero-dashboard-users-"));
    const db = await startMysqlContainer({
      namePrefix: "sf-zero-dashboard-users",
      database: "wordpress",
      rootPassword: "disposable-zero-v2-proof",
      flavor: "mariadb",
    });
    const rt = await startRuntime();
    try {
      const wp = await installWordpress(rt, work, db, "zero-dashboard-users.test", {
        plugins: false,
      });
      // The engine's mu-plugin loader is what registers the filters.
      expect(
        wp("eval", "echo function_exists('next_admin_apply_user_search_params') ? 'yes' : 'no';"),
      ).toBe("yes");

      const user = (login: string, role: string, first: string) =>
        Number(
          wp(
            "user",
            "create",
            login,
            `${login}@example.test`,
            `--role=${role}`,
            `--first_name=${first}`,
            "--porcelain",
          ).trim(),
        );
      // Two more published authors: core lists authors to anyone.
      for (const login of ["alice", "bob"]) {
        const id = user(login, "author", login === "alice" ? "Alice" : "Bob");
        wp(
          "post",
          "create",
          `--post_author=${id}`,
          "--post_status=publish",
          `--post_title=${login}`,
        );
      }
      const callers = {
        anonymous: 0,
        subscriber: user("sam", "subscriber", "Sam"),
        editor: user("eve", "editor", "Eve"),
        administrator: 1,
      };

      writeFileSync(path.join(work, "lists.php"), LISTS_SCRIPT);
      const run = Bun.spawnSync({
        cmd: [
          "php",
          "-d",
          "display_errors=stderr",
          path.join(work, "cache/wp-cli.phar"),
          `--path=${path.join(rt.root, "__wp__")}`,
          "eval-file",
          path.join(work, "lists.php"),
        ],
        env: {
          ...process.env,
          SF_CALLERS: JSON.stringify(callers),
          SF_FILTERS: JSON.stringify(FILTERS),
        },
        stdout: "pipe",
        stderr: "pipe",
      });
      expect(run.exitCode, run.stderr.toString()).toBe(0);
      const lists = listsSchema.parse(JSON.parse(run.stdout.toString()));

      // The administrator authors the post WordPress installs.
      const authors = ["admin", "alice", "bob"];
      for (const caller of ["anonymous", "subscriber", "editor"]) {
        expect({ caller, lists: lists[caller] }).toEqual({
          caller,
          lists: Object.fromEntries(Object.keys(FILTERS).map((name) => [name, authors])),
        });
      }
      expect(lists.administrator).toEqual({
        none: ["admin", "alice", "bob", "eve", "sam"],
        email_search: ["alice"],
        email_search_not: ["admin", "bob", "eve", "sam"],
        name_search: ["alice"],
        name_search_not: ["admin", "bob", "eve", "sam"],
        registered_after: [],
        registered_before: [],
      });
    } finally {
      rt.stop();
      db.stop();
      rmSync(work, { recursive: true, force: true });
    }
  },
  MYSQL_SETUP_TIMEOUT_MS + 120_000,
);
