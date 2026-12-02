// The runtime's HTML lanes place markup where the finalizer does, on the same
// cases: runtime/tests/fixtures/html-contract/anchors.json. The finalizer
// reads them in `html_contract_anchors_match_the_shared_fixture`
// (crates/stattic-runtime-core/src/content/mod.rs). An engine that answers
// differently on purpose says so in the case's `differs`.
import { expect, test } from "bun:test";
import path from "node:path";

import { z } from "zod";

import { PHP_BINARY } from "./harness.ts";

const FIXTURE_DIR = path.join(import.meta.dir, "fixtures/html-contract");

const offset = z.number().int().nullable();
const offsetsSchema = z.object({
  head: offset,
  bodyStart: offset.optional(),
  bodyEnd: offset.optional(),
});
type Offsets = z.infer<typeof offsetsSchema>;
const caseSchema = offsetsSchema.extend({
  name: z.string(),
  headEnd: offset,
  differs: z.record(z.string(), offsetsSchema.partial().extend({ why: z.string() })).optional(),
});
type Case = z.infer<typeof caseSchema>;
const placedSchema = z.record(
  z.string(),
  z.object({ static: offsetsSchema, dynamic: offsetsSchema, dynamicInWrites: offsetsSchema }),
);
type Placed = z.infer<typeof placedSchema>;

const fixture = z
  .object({ cases: z.array(caseSchema) })
  .parse(await Bun.file(path.join(FIXTURE_DIR, "anchors.json")).json());

function placed(): Placed {
  const run = Bun.spawnSync({
    cmd: [PHP_BINARY, path.join(FIXTURE_DIR, "anchors.php")],
    stdout: "pipe",
    stderr: "pipe",
  });
  if (run.exitCode !== 0) {
    throw new Error(`anchors.php failed: ${run.stderr.toString()}${run.stdout.toString()}`);
  }
  return placedSchema.parse(JSON.parse(run.stdout.toString()));
}

// What one runtime lane should answer: the shared case, unless it differs.
function expected(
  entry: Case,
  lane: "runtime-static" | "runtime-dynamic",
  keys: (keyof Offsets)[],
) {
  const { why: _why, ...own } = entry.differs?.[lane] ?? { why: "" };
  return Object.fromEntries(keys.map((key) => [key, key in own ? own[key] : entry[key]]));
}

test("the runtime places head and body markup at the shared anchors", () => {
  const results = placed();
  expect(Object.keys(results)).toEqual(fixture.cases.map((entry) => entry.name));
  for (const entry of fixture.cases) {
    const result = results[entry.name];
    if (!result) throw new Error(`anchors.php returned nothing for ${entry.name}`);
    expect({ name: entry.name, ...result.static }).toEqual({
      name: entry.name,
      ...expected(entry, "runtime-static", ["head"]),
    });
    const dynamic = expected(entry, "runtime-dynamic", ["head", "bodyStart", "bodyEnd"]);
    expect({ name: entry.name, ...result.dynamic }).toEqual({ name: entry.name, ...dynamic });
    // However the response is cut into writes.
    expect({ name: entry.name, ...result.dynamicInWrites }).toEqual({
      name: entry.name,
      ...dynamic,
    });
  }
});

test("every deliberate difference names its engine and its reason", () => {
  for (const entry of fixture.cases) {
    for (const [lane, difference] of Object.entries(entry.differs ?? {})) {
      expect(["runtime-static", "runtime-dynamic"]).toContain(lane);
      expect(difference.why.length).toBeGreaterThan(0);
    }
  }
});
