import { afterAll, beforeAll, beforeEach, expect, test } from "bun:test";
import { existsSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import path from "node:path";

import { api, startRuntime, type Runtime } from "./harness";

let rt: Runtime;

beforeAll(async () => {
  rt = await startRuntime();
});

afterAll(() => {
  rt?.stop();
});

function siteRoot(): string {
  return path.dirname(path.dirname(rt.storageRoot));
}

function wpLoadPath(): string {
  return path.join(siteRoot(), "wp-load.php");
}

function wpOptionsDumpPath(): string {
  return path.join(siteRoot(), "wp-options-dump.json");
}

beforeEach(() => {
  rmSync(wpLoadPath(), { force: true });
  rmSync(wpOptionsDumpPath(), { force: true });
});

test("PUT /spaces/{spaceId}/site-metadata validates input, reports 503 without WordPress, and writes allowlisted options via update_option", async () => {
  const spaceId = "spc_site_meta_test";

  // 1. Missing/invalid fields return 422 before touching WordPress.
  const bad = await api(
    rt,
    "PUT",
    `/__spacefast/api.php/spaces/${spaceId}/site-metadata`,
    "update_space_site_metadata",
    { space_id: spaceId },
    { title: "Hello", primary_hostname: "" },
  );
  expect(bad.status).toBe(422);
  // SAFETY: 422 problem response carries a string `code` field.
  const badBody = (await bad.json()) as { code?: string };
  expect(badBody.code).toBe("space_site_metadata_invalid");

  // 2. Without wp-load.php on the box, return 503 runtime_wordpress_unavailable
  //    so the control plane falls back to WP Cloud.
  const missingWp = await api(
    rt,
    "PUT",
    `/__spacefast/api.php/spaces/${spaceId}/site-metadata`,
    "update_space_site_metadata",
    { space_id: spaceId },
    {
      title: "Space Title",
      description: "Space Description",
      icon_url: "https://example.test/icon.png",
      primary_hostname: "space.example.test",
    },
  );
  expect(missingWp.status).toBe(503);
  // SAFETY: 503 problem response carries a string `code` field.
  const missingWpBody = (await missingWp.json()) as { code?: string };
  expect(missingWpBody.code).toBe("runtime_wordpress_unavailable");

  // 3. With WordPress available, update all 5 allowlisted options (ignoring any
  //    plugin stdout noise during boot).
  const dumpFile = wpOptionsDumpPath();
  writeFileSync(
    wpLoadPath(),
    `<?php
echo "plugin boot noise\\n";
$GLOBALS['wpdb'] = new class {
    public string $last_error = '';
};
function get_option(string $name, mixed $default = false): mixed {
    $path = ${JSON.stringify(dumpFile)};
    $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
    if (!is_array($data) || !array_key_exists($name, $data)) return $default;
    return $data[$name];
}
function update_option(string $name, mixed $value): bool {
    $path = ${JSON.stringify(dumpFile)};
    $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
    if (!is_array($data)) $data = [];
    if ($name === 'blogname' && $value === '__TRIGGER_DB_ERROR__') {
        $GLOBALS['wpdb']->last_error = 'MySQL server has gone away';
        return false;
    }
    $data[$name] = $value;
    file_put_contents($path, json_encode($data));
    return true;
}
`,
  );

  const ok = await api(
    rt,
    "PUT",
    `/__spacefast/api.php/spaces/${spaceId}/site-metadata`,
    "update_space_site_metadata",
    { space_id: spaceId },
    {
      title: "O'Reilly & Co.",
      description: "Fast site",
      icon_url: "https://example.test/favicon.png",
      primary_hostname: "oreilly.example.test",
    },
  );
  expect(ok.status).toBe(200);
  // SAFETY: 200 response carries space_id and updated option names.
  const okBody = (await ok.json()) as { space_id: string; updated: string[] };
  expect(okBody).toEqual({
    space_id: spaceId,
    updated: [
      "spacefast_space_title",
      "blogname",
      "spacefast_space_icon",
      "spacefast_space_primary_hostname",
      "blogdescription",
    ],
  });
  expect(existsSync(dumpFile)).toBe(true);
  expect(JSON.parse(readFileSync(dumpFile, "utf8"))).toEqual({
    spacefast_space_title: "",
    blogname: "O'Reilly & Co.",
    spacefast_space_icon: "https://example.test/favicon.png",
    spacefast_space_primary_hostname: "oreilly.example.test",
    blogdescription: "Fast site",
  });

  // 4. Null description leaves blogdescription untouched, null icon writes "".
  rmSync(dumpFile, { force: true });
  const withoutDesc = await api(
    rt,
    "PUT",
    `/__spacefast/api.php/spaces/${spaceId}/site-metadata`,
    "update_space_site_metadata",
    { space_id: spaceId },
    {
      title: "No Desc",
      description: null,
      icon_url: null,
      primary_hostname: "nodesc.example.test",
    },
  );
  expect(withoutDesc.status).toBe(200);
  expect(JSON.parse(readFileSync(dumpFile, "utf8"))).toEqual({
    spacefast_space_title: "",
    blogname: "No Desc",
    spacefast_space_icon: "",
    spacefast_space_primary_hostname: "nodesc.example.test",
  });

  // 5. Multibyte UTF-8 values within character caps (even >2048 bytes) succeed.
  const multibyteIcon = `https://example.test/${"é".repeat(1500)}`;
  expect(Buffer.byteLength(multibyteIcon, "utf8")).toBeGreaterThan(2048);
  const multibyte = await api(
    rt,
    "PUT",
    `/__spacefast/api.php/spaces/${spaceId}/site-metadata`,
    "update_space_site_metadata",
    { space_id: spaceId },
    {
      title: "Café",
      description: "Éclair",
      icon_url: multibyteIcon,
      primary_hostname: "cafe.example.test",
    },
  );
  expect(multibyte.status).toBe(200);
  expect(JSON.parse(readFileSync(dumpFile, "utf8")).spacefast_space_icon).toBe(multibyteIcon);

  // 6. Monotonic generation rejects an older out-of-order PUT without overwriting newer options.
  const newerGen = await api(
    rt,
    "PUT",
    `/__spacefast/api.php/spaces/${spaceId}/site-metadata`,
    "update_space_site_metadata",
    { space_id: spaceId },
    {
      title: "Newer Title",
      primary_hostname: "newer.example.test",
      generation: 200,
    },
  );
  expect(newerGen.status).toBe(200);
  const staleGen = await api(
    rt,
    "PUT",
    `/__spacefast/api.php/spaces/${spaceId}/site-metadata`,
    "update_space_site_metadata",
    { space_id: spaceId },
    {
      title: "Stale Title",
      primary_hostname: "stale.example.test",
      generation: 150,
    },
  );
  expect(staleGen.status).toBe(200);
  // SAFETY: 200 stale response carries space_id, empty updated, and stale: true.
  const staleGenBody = (await staleGen.json()) as {
    space_id: string;
    updated: string[];
    stale?: boolean;
  };
  expect(staleGenBody).toEqual({
    space_id: spaceId,
    updated: [],
    stale: true,
  });
  const afterStale = JSON.parse(readFileSync(dumpFile, "utf8"));
  expect(afterStale.blogname).toBe("Newer Title");
  expect(afterStale.spacefast_space_primary_hostname).toBe("newer.example.test");

  // 7. A WordPress DB error returns 503 runtime_site_metadata_write_failed.
  const dbErr = await api(
    rt,
    "PUT",
    `/__spacefast/api.php/spaces/${spaceId}/site-metadata`,
    "update_space_site_metadata",
    { space_id: spaceId },
    {
      title: "__TRIGGER_DB_ERROR__",
      primary_hostname: "err.example.test",
      generation: 300,
    },
  );
  expect(dbErr.status).toBe(503);
  // SAFETY: 503 problem response carries a string `code` field.
  const dbErrBody = (await dbErr.json()) as { code?: string };
  expect(dbErrBody.code).toBe("runtime_site_metadata_write_failed");
});
