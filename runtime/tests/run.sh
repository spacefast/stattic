#!/usr/bin/env bash
# Single entry point for the runtime test suite:
#   1. php -l on every PHP file under runtime/
#   2. pure-function unit tests (php)
#   3. native runtime test-tool build (cargo)
#   4. HTTP integration tests against php -S fixture roots (bun)
set -euo pipefail

RUNTIME_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REPO_ROOT="$(cd "$RUNTIME_DIR/.." && pwd)"

command -v php >/dev/null || { echo "php is required (8.5 with sodium, curl and zip)" >&2; exit 1; }
php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 5 ? 0 : 1);' || {
  echo "PHP 8.5.x is required; found $(php -r 'echo PHP_VERSION;')" >&2
  exit 1
}
command -v bun >/dev/null || { echo "bun is required" >&2; exit 1; }
command -v cargo >/dev/null || { echo "cargo is required" >&2; exit 1; }

# CI runs the preparation as its own Turbo task, beside the workspace builds.
if [[ "${SPACEFAST_RUNTIME_PREPARED:-}" != 1 ]]; then
  bash "$RUNTIME_DIR/tests/prepare.sh"
fi
# The debug binary prepare.sh built, or in CI the packaged one it left alone.
SPACEFAST_RUNTIME_BIN="$(bash "$RUNTIME_DIR/tests/runtime-binary.sh")"
export SPACEFAST_RUNTIME_BIN

echo "==> runtime integration tests"
# Scoped to the runtime dir so the suite runs from one working directory.
cd "$RUNTIME_DIR"
test_args=(test)
if [[ -n "${SPACEFAST_BUN_COVERAGE_DIR:-}" ]]; then
  mkdir -p "$SPACEFAST_BUN_COVERAGE_DIR"
  test_args+=(
    --coverage
    --coverage-reporter=lcov
  )
fi
workers="${SPACEFAST_RUNTIME_TEST_WORKER_COUNT:-1}"
[[ "$workers" =~ ^[1-8]$ ]] || {
  echo "invalid SPACEFAST_RUNTIME_TEST_WORKER_COUNT: $workers" >&2
  exit 2
}
# The worker pool waits with `wait -n`; fail before any build on older bash.
[[ "$workers" = 1 ]] || (( BASH_VERSINFO[0] > 4 || (BASH_VERSINFO[0] == 4 && BASH_VERSINFO[1] >= 3) )) || {
  echo "SPACEFAST_RUNTIME_TEST_WORKER_COUNT > 1 needs bash 4.3 or newer" >&2
  exit 2
}
if [[ -n "${SPACEFAST_RUNTIME_TEST_SHARD:-}" ]]; then
  [[ "$workers" = 1 ]] || {
    echo "SPACEFAST_RUNTIME_TEST_SHARD requires one worker" >&2
    exit 2
  }
  [[ "$SPACEFAST_RUNTIME_TEST_SHARD" =~ ^[1-9][0-9]*/[1-9][0-9]*$ ]] || {
    echo "invalid SPACEFAST_RUNTIME_TEST_SHARD: $SPACEFAST_RUNTIME_TEST_SHARD" >&2
    exit 2
  }
  test_args+=("--shard=$SPACEFAST_RUNTIME_TEST_SHARD")
fi
test_args+=(--timeout 30000)

# Lint, PHP units and the instrumented compiler build run once. Independent
# Bun processes divide the files and release their application state on exit.
# A few files dominate the suite, and a fixed shard per worker left half the
# workers idle while the slowest shards finished. Cut three shards per worker
# and start the next one whenever a worker frees up.
# Files that spend most of their time holding requests in flight on purpose.
# Each starts first in its own process, so the suite's floor never waits
# behind other shards, wherever Bun's file order puts the file.
# Poppy owns an API database and must exit before another file imports the
# cached API client. A dedicated child also keeps it out of general shards.
# Start the 300-table capacity probe before WordPress fixtures contend for DDL.
# The access-page suite imports the API test environment; its process must exit
# before another fixture can inherit that environment's Postgres DATABASE_URL.
# The version-delete tombstone suite drives the API against PHP the same way.
# The two Zero v2 WordPress acceptances each install WordPress on MariaDB and
# run for about 20s and 70s; in a general shard they set the suite's floor.
# The TypedPress Space role, SpacePress preview sign-in and SpacePress Admin
# embed acceptances do the same. Like access-chain.test.ts and wp-api.test.ts, each sets the control plane's signing key in process.env
# before importing runtime/auth.ts, which caches the first key it reads: two
# such files in one process sign with one key and verify against another, so
# none of them may share a process with each other or with the general shard.
# zero-v2-worker.test.ts runs ~44s and zero-v2-realtime, installer-update, and
# content-source-sync land in 50-62s general shards; launching them up front
# eliminates the long solo tail at the end of the suite.
# spacepress-preview.test.ts runs ~58s on its own; launching it up front avoids
# a 70s solo tail inside a late general shard.
long_files=(tests/spacepress-preview.test.ts tests/typedpress-publish.test.ts tests/db-broker.test.ts tests/admission.test.ts tests/poppy-publish.test.ts tests/connectors-publish.test.ts tests/access-page.test.ts tests/version-delete-tombstones.test.ts tests/zero-v2-hosted.test.ts tests/zero-v2-write-seed.test.ts tests/zero-v2-worker.test.ts tests/zero-v2-realtime.test.ts tests/installer-update.test.ts tests/content-source-sync.test.ts tests/typedpress-space-role.test.ts tests/spacepress-preview-sign-in.test.ts tests/access-chain.test.ts tests/wp-api.test.ts tests/spacepress-preview-parity.test.ts tests/spacepress-admin-embed.test.ts)
reports=()
# Each process writes a JUnit report, the proof that the suite really ran.
junit_dir="$(mktemp -d)"
trap 'rm -rf "$junit_dir"' EXIT
junit_reports=()
running=0
last_pid=
status=0
launch() {
  local name="$1"
  shift
  if [[ "$running" -ge "$workers" ]]; then
    if [[ "$workers" = 1 ]]; then
      # A bare `wait` returns 0 whatever the child did; wait on the child.
      wait "$last_pid" || status=1
    else
      wait -n || status=1
    fi
    running=$((running - 1))
  fi
  local args=("${test_args[@]}" "$@" --reporter=junit "--reporter-outfile=$junit_dir/$name.xml")
  junit_reports+=("$junit_dir/$name.xml")
  if [[ -n "${SPACEFAST_BUN_COVERAGE_DIR:-}" ]]; then
    local coverage="$SPACEFAST_BUN_COVERAGE_DIR/$name"
    mkdir -p "$coverage"
    args+=("--coverage-dir=$coverage")
    reports+=("$coverage/lcov.info")
  fi
  bun "${args[@]}" &
  last_pid=$!
  running=$((running + 1))
}
ignore_args=()
for file in "${long_files[@]}"; do
  launch "$(basename "$file" .test.ts)" "./$file"
  ignore_args+=("--path-ignore-patterns=$file")
done
if [[ -n "${SPACEFAST_RUNTIME_TEST_SHARD:-}" ]]; then
  launch "selected-shard" "${ignore_args[@]}" tests
else
  shard_count=$((workers * 3))
  [[ "$workers" != 1 ]] || shard_count=1
  for ((shard = 1; shard <= shard_count; shard++)); do
    launch "shard-$shard" "${ignore_args[@]}" "--shard=$shard/$shard_count" tests
  done
fi
for ((; running > 0; running--)); do
  if [[ "$workers" = 1 ]]; then
    wait "$last_pid" || status=1
  else
    wait -n || status=1
  fi
done
# A process that selects no file writes no report, so the suite as a whole
# must have run at least one test case.
grep -qs '<testcase' "${junit_reports[@]}" || {
  echo "runtime tests reported success without running a test" >&2
  status=1
}
if [[ "${#reports[@]}" -gt 0 ]]; then
  # Bun writes no report for a shard whose files load no instrumented source
  # (they only drive PHP).
  written=()
  for report in "${reports[@]}"; do
    [[ -s "$report" ]] && written+=("$report")
  done
  [[ "${#written[@]}" -eq 0 ]] || cat "${written[@]}" > "$SPACEFAST_BUN_COVERAGE_DIR/lcov.info"
  rm -f -- "${reports[@]}"
fi
exit "$status"
