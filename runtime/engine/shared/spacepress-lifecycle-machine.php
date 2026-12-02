<?php
declare(strict_types=1);

// The SpacePress lifecycle as two explicit state machines, with no I/O: every
// function here takes what the caller read from disk and returns what to do.
// The callers (spacepress-preview.php, spacepress.php, admin/management.php)
// read the files, hold the locks and write the results.
//
// Machine A, a preview's SQLite instance, in
// `spaces/<space>/previews/<version>/state.json`:
//
//   unseeded -> seeding -> ready
//                       -> failed -> seeding (after retry_after)
//   ready (SQLite corruption), seeding (seeder died) -> seeding
//   any -> pruning (prune, only with the exclusive lock)
//
// Readers hold `.preview.lock` shared for the whole request. A seed, a repair
// and a prune need it exclusive, so a prune never removes a preview a request
// still serves.
//
// Machine B, a version's production lifecycle, in
// `versions/<version>/.spacepress-compiled/lifecycle.json`, written only under
// the Space's `zero-v2-finalize.lock`:
//
//   compiling -> preview_only -> initializing -> live_initialized
//                                initializing -> preview_only (initialize failed)
//
// `live_active` (the production route serves it) and `superseded` (initialized
// once, but another version initialized on the WordPress since) are read from
// the route pointer and `spacepress-current.json`, never stored: a route write
// changes them without the finalize lock.
//
// Both machines also read the markers older engines write and read
// (`ready.json`, `manifest.json`, `finalized.json`), and their callers keep
// writing them, so a box can roll back to an older engine.

const SF_SP_PREVIEW_PHASES = ['unseeded', 'seeding', 'ready', 'failed', 'pruning'];
const SF_SP_VERSION_STORED_PHASES = ['preview_only', 'initializing', 'live_initialized'];
const SF_SP_PREVIEW_RETRY_BASE_SECONDS = 5;
const SF_SP_PREVIEW_RETRY_MAX_SECONDS = 120;

/** Whether a request's serving authority is a production host: it serves live, whatever version it resolved. */
function _sf_sp_production_host(array $serving): bool
{
    $routeName = is_string($serving['route_name'] ?? null) ? $serving['route_name'] : '';
    return empty($serving['immutable']) && in_array($routeName, ['', 'production', 'live'], true);
}

/**
 * The serving lane, `live` or `preview`. A version or branch host, and a
 * request with no host (a Worker, a relay, a cron run), serves live only for
 * the version the production route names.
 */
function _sf_sp_serving_lane(bool $productionHost, ?string $liveVersionId, string $versionId): string
{
    return $productionHost || $liveVersionId === $versionId ? 'live' : 'preview';
}

/** Seconds a failed seed waits before the next one: 5, 10, 20 ... up to two minutes. */
function _sf_sp_preview_retry_seconds(int $failures): int
{
    $exponent = max(0, min($failures - 1, 10));
    return min(SF_SP_PREVIEW_RETRY_BASE_SECONDS * (2 ** $exponent), SF_SP_PREVIEW_RETRY_MAX_SECONDS);
}

/**
 * Read both engine generations' seed markers. With a database on disk,
 * missing or conflicting metadata never proves that it can be reset.
 */
function _sf_sp_preview_read_state(array $snapshot): array
{
    $stored = $snapshot['state'] ?? [];
    $ready = $snapshot['ready'] ?? [];
    $phase = $stored['phase'] ?? null;
    $storedReady = $phase === 'ready';
    $readyBuild = $ready['build'] ?? null;
    $pinned = $snapshot['pinned_build'] ?? null;
    $builds = array_unique(array_filter([$storedReady ? ($stored['build'] ?? null) : null, $readyBuild, $pinned], 'is_string'));
    $build = count($builds) === 1 ? reset($builds) : null;
    $knownReady = $storedReady || $readyBuild !== null;
    $repairable = $knownReady && $build !== null
        && $snapshot['scope'] && $snapshot['database']
        && ($pinned !== null || $build === $snapshot['version_build']);
    $compatiblePhase = $storedReady || !in_array($phase, SF_SP_PREVIEW_PHASES, true);
    $complete = $repairable && $pinned !== null && $readyBuild === $build
        && $compatiblePhase && $snapshot['store'];
    $corrupt = $snapshot['database_corrupt'] ?? false;
    $protected = $knownReady || ($snapshot['ready_marker'] ?? false) || ($snapshot['store_receipt'] ?? false)
        || (($snapshot['database_files'] ?? $snapshot['database']) && $phase !== 'seeding' && $phase !== 'failed');

    return [
        'phase' => $knownReady ? 'ready' : (in_array($phase, SF_SP_PREVIEW_PHASES, true) ? $phase : 'unseeded'),
        'build' => $build,
        'failures' => is_int($stored['failures'] ?? null) ? max(0, $stored['failures']) : 0,
        'retry_after' => is_int($stored['retry_after'] ?? null) ? $stored['retry_after'] : null,
        'intact' => $complete && !$corrupt,
        'repair_metadata' => $repairable && !$complete,
        'finish_seed' => $phase === 'seeding' && !$knownReady && !($snapshot['ready_marker'] ?? false)
            && $pinned !== null && ($snapshot['receipt_build'] ?? null) === $pinned
            && $snapshot['scope'] && $snapshot['database'] && !$corrupt,
        'protected' => $protected && !($complete && $corrupt),
    ];
}

/**
 * The next step for one preview. Events:
 *   request         ['lock' => 'shared'|'exclusive'|'busy', 'now' => int]
 *   seed_succeeded  ['build' => string]
 *   seed_failed     ['now' => int]
 *   prune           ['lock' => 'exclusive'|'busy']
 *
 * Returns ['decision' => ..., 'state' => the state to store, when it changes].
 * Decisions: serve, repair_metadata, finish_seed, unavailable, escalate (take the lock
 * exclusive and ask again), preparing (another request holds it), backoff
 * (a failed seed is not retried yet), seed (reset and seed), stored, skip, prune.
 *
 * @return array{decision: string, state?: array, retry_after?: int}
 */
function _sf_sp_preview_transition(array $state, array $event): array
{
    $phase = $state['phase'] ?? null;
    if (!in_array($phase, SF_SP_PREVIEW_PHASES, true)) {
        throw new InvalidArgumentException('Unknown SpacePress preview phase.');
    }
    switch ($event['type'] ?? null) {
        case 'request':
            $lock = $event['lock'] ?? null;
            $now = (int) ($event['now'] ?? 0);
            // Another request seeds, repairs or prunes it: never wait in a PHP worker.
            if ($lock === 'busy') return ['decision' => 'preparing'];
            if ($state['intact']) return ['decision' => 'serve'];
            if ($state['repair_metadata']) {
                return ['decision' => $lock === 'exclusive' ? 'repair_metadata' : 'escalate'];
            }
            if ($state['finish_seed']) {
                return $lock === 'exclusive' ? ['decision' => 'finish_seed', 'state' => $state] : ['decision' => 'escalate'];
            }
            if ($state['protected']) return ['decision' => 'unavailable'];
            if ($phase === 'failed' && is_int($state['retry_after'] ?? null) && $now < $state['retry_after']) {
                return ['decision' => 'backoff', 'retry_after' => $state['retry_after'] - $now];
            }
            // A fresh or interrupted seed, or a confirmed corrupt database.
            if ($lock !== 'exclusive') return ['decision' => 'escalate'];
            return ['decision' => 'seed', 'state' => [
                'phase' => 'seeding',
                'build' => null,
                'failures' => $phase === 'failed' ? (int) ($state['failures'] ?? 0) : 0,
                'retry_after' => null,
            ]];
        case 'seed_succeeded':
            if ($phase !== 'seeding') throw new InvalidArgumentException('Only a seeding preview can become ready.');
            if (!is_string($event['build'] ?? null) || $event['build'] === '') {
                throw new InvalidArgumentException('A ready preview names the build it seeded.');
            }
            return ['decision' => 'stored', 'state' => ['phase' => 'ready', 'build' => $event['build'], 'failures' => 0, 'retry_after' => null]];
        case 'seed_failed':
            if ($phase !== 'seeding') throw new InvalidArgumentException('Only a seeding preview can fail.');
            $failures = (int) ($state['failures'] ?? 0) + 1;
            return ['decision' => 'stored', 'state' => [
                'phase' => 'failed',
                'build' => null,
                'failures' => $failures,
                'retry_after' => (int) ($event['now'] ?? 0) + _sf_sp_preview_retry_seconds($failures),
            ]];
        case 'prune':
            // A request that serves or seeds it holds the lock.
            if (($event['lock'] ?? null) !== 'exclusive') return ['decision' => 'skip'];
            return ['decision' => 'prune', 'state' => ['phase' => 'pruning', 'build' => null, 'failures' => 0, 'retry_after' => null]];
    }
    throw new InvalidArgumentException('Unknown SpacePress preview event.');
}

/**
 * One version's production lifecycle. `$snapshot`:
 *   version_id          the version
 *   lifecycle           decoded lifecycle.json, or null
 *   finalized           decoded finalized.json, or null
 *   ready               decoded ready.json, or null
 *   live_version_id     the version the production route serves, or null
 *   current_version_id  the version last initialized on the WordPress, or null
 *
 * `ready.json` alone says initialized, for this engine and older ones alike.
 * `baseline_version_id` is false when no marker records it.
 *
 * @return array{phase: string, stored: ?string, baseline_version_id: string|null|false, live_version_id: ?string, current_version_id: ?string, version_id: string, last_error: ?string}
 */
function _sf_sp_version_read_state(array $snapshot): array
{
    $versionId = (string) ($snapshot['version_id'] ?? '');
    $lifecycle = is_array($snapshot['lifecycle'] ?? null) ? $snapshot['lifecycle'] : null;
    $finalized = is_array($snapshot['finalized'] ?? null) ? $snapshot['finalized'] : null;
    $ready = is_array($snapshot['ready'] ?? null);
    $live = is_string($snapshot['live_version_id'] ?? null) ? $snapshot['live_version_id'] : null;
    $current = is_string($snapshot['current_version_id'] ?? null) ? $snapshot['current_version_id'] : null;
    $stored = $lifecycle !== null && in_array($lifecycle['phase'] ?? null, SF_SP_VERSION_STORED_PHASES, true)
        ? $lifecycle['phase']
        : null;
    $baseline = false;
    // Recompilation updates finalized.json on both engines. An older engine
    // may have left the newer lifecycle document at the previous baseline.
    foreach ([$finalized, $lifecycle] as $marker) {
        if (is_array($marker) && array_key_exists('baseline_version_id', $marker)
            && ($marker['baseline_version_id'] === null || is_string($marker['baseline_version_id']))) {
            $baseline = $marker['baseline_version_id'];
            break;
        }
    }
    if ($ready) {
        $phase = $live === $versionId ? 'live_active' : ($current === $versionId ? 'live_initialized' : 'superseded');
    } elseif ($finalized === null && $stored === null) {
        $phase = 'compiling';
    } elseif ($stored === 'initializing') {
        $phase = 'initializing';
    } else {
        // `live_initialized` without ready.json: an older engine removed the
        // marker, or the marker write was lost. Initialize again; it resumes.
        $phase = 'preview_only';
    }
    return [
        'phase' => $phase,
        'stored' => $stored,
        'baseline_version_id' => $baseline,
        'live_version_id' => $live,
        'current_version_id' => $current,
        'version_id' => $versionId,
        'last_error' => is_string($lifecycle['last_error'] ?? null) ? $lifecycle['last_error'] : null,
    ];
}

/** Whether a version finished its finalize, with or without a database. */
function _sf_sp_version_finalized(array $state): bool
{
    return $state['phase'] !== 'compiling';
}

/** Whether a version ran its production initialize on the Space's WordPress. */
function _sf_sp_version_initialized(array $state): bool
{
    return in_array($state['phase'], ['live_initialized', 'live_active', 'superseded'], true);
}

/**
 * The next step for one version. Events:
 *   finalized        ['baseline_version_id' => ?string]
 *   initialize       ['expected_live_version_id' => ?string, 'checks_live' => bool]
 *                    (read under the finalize lock: the live-version check and
 *                    the migration are one step)
 *   recompiled       ['baseline_version_id' => ?string]
 *   initialized      []
 *   initialize_failed ['error' => string]
 *   activate         ['route_name' => string]
 *
 * @return array{decision: string, state?: array, code?: string, recompile?: bool}
 */
function _sf_sp_version_transition(array $state, array $event): array
{
    $phase = $state['phase'] ?? null;
    $stored = static fn (string $next, array $extra = []): array => [
        'phase' => $next,
        'version_id' => $state['version_id'],
        'baseline_version_id' => array_key_exists('baseline_version_id', $extra)
            ? $extra['baseline_version_id']
            : ($state['baseline_version_id'] === false ? null : $state['baseline_version_id']),
    ] + (isset($extra['last_error']) ? ['last_error' => $extra['last_error']] : []);
    switch ($event['type'] ?? null) {
        case 'finalized':
            // A replayed finalize records the same baseline again.
            if (_sf_sp_version_initialized($state)) return ['decision' => 'noop'];
            return ['decision' => 'stored', 'state' => $stored('preview_only', ['baseline_version_id' => $event['baseline_version_id'] ?? null])];
        case 'initialize':
            if ($phase === 'compiling') return ['decision' => 'refuse', 'code' => 'version_not_found'];
            // A replay after its own route switch landed, or a rollback to a
            // version that was live before: nothing left to migrate.
            if (_sf_sp_version_initialized($state)) return ['decision' => 'noop'];
            $live = $state['live_version_id'];
            if (($event['checks_live'] ?? false) === true
                && $live !== ($event['expected_live_version_id'] ?? null)
                && $live !== $state['version_id']) {
                return ['decision' => 'refuse', 'code' => 'spacepress_promote_live_changed'];
            }
            // Its migrations were compiled against the version initialized at
            // its finalize. An initialize that moved the baseline pointer to
            // this version and died before its ready marker resumes.
            $current = $state['current_version_id'];
            $recompile = $state['baseline_version_id'] !== $current && $current !== $state['version_id'];
            return ['decision' => 'initialize', 'recompile' => $recompile, 'state' => $stored('initializing')];
        case 'recompiled':
            if ($phase !== 'initializing') throw new InvalidArgumentException('Only an initializing version is compiled again.');
            return ['decision' => 'stored', 'state' => $stored('initializing', ['baseline_version_id' => $event['baseline_version_id'] ?? null])];
        case 'initialized':
            if ($phase !== 'initializing') throw new InvalidArgumentException('Only an initializing version becomes initialized.');
            return ['decision' => 'stored', 'state' => $stored('live_initialized')];
        case 'initialize_failed':
            if ($phase !== 'initializing') throw new InvalidArgumentException('Only an initializing version can fail to initialize.');
            return ['decision' => 'stored', 'state' => $stored('preview_only', ['last_error' => substr((string) ($event['error'] ?? ''), 0, 500)])];
        case 'activate':
            if ($phase === 'compiling') return ['decision' => 'refuse', 'code' => 'zero_v2_not_initialized'];
            // A route write never migrates: it is a short, retried request.
            // Other routes serve previews.
            if (($event['route_name'] ?? null) === 'production' && !_sf_sp_version_initialized($state)) {
                return ['decision' => 'refuse', 'code' => 'spacepress_promote_initialize_required'];
            }
            return ['decision' => 'allow'];
    }
    throw new InvalidArgumentException('Unknown SpacePress version event.');
}
