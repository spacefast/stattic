<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/context.php';
require_once __DIR__ . '/../shared/storage.php';
require_once __DIR__ . '/../shared/record-store.php';
require_once __DIR__ . '/../shared/pointers.php';
require_once __DIR__ . '/../shared/lock.php';
require_once __DIR__ . '/upload.php';

const STATTIC_RUNTIME_CLEANUP_DEFAULT_GRACE_SECONDS = 3600;
const STATTIC_RUNTIME_CLEANUP_MAX_GRACE_SECONDS = 86400;
// Upload JWTs live up to 15 minutes (RUNTIME_UPLOAD_SESSION_TTL_SECONDS = 900).
// Keep released/expired session records at least 20 minutes (15m + 5m skew) so
// lazy upload-session recreation remains blocked for the full credential life.
const STATTIC_RUNTIME_CLEANUP_SESSION_MIN_RETENTION_SECONDS = 1200;
const STATTIC_RUNTIME_CLEANUP_SESSION_MAX_BYTES = STATTIC_RUNTIME_VERSION_CATALOG_MAX_BYTES;
const STATTIC_RUNTIME_CLEANUP_SCAN_CHUNK_BYTES = 262144;
const STATTIC_RUNTIME_CLEANUP_SCAN_OVERLAP_BYTES = 128;
const STATTIC_RUNTIME_CLEANUP_PHASE2_LOCKED_RESCAN_LIMIT = 8;
const STATTIC_RUNTIME_CLEANUP_PHASE2_MAX_RETRIES = 2;

// Explicit, operator-triggered garbage cleanup for one Space's runtime box.
// Never called from cron or housekeeping.
//
// Locking model:
// - Dry-run (`dry_run: true`): holds ZERO exclusive locks so scans never stall
//   publishes or visitor /storage uploads.
// - Execute (`dry_run: false`): Phase 1 scans immutable version trees and CAS
//   shards lock-free; Phase 2 acquires `space write lock` -> `CAS-GC LOCK_EX`
//   only for the short critical section that re-verifies dynamic roots and
//   unlinks provably unreferenced/stale entries.

function _stattic_runtime_cleanup_space_garbage(string $privateRoot, string $spaceId, array $claims): void
{
    $body = _stattic_json_body();
    if (array_key_exists('dry_run', $body) && !is_bool($body['dry_run'])) {
        _stattic_problem_response(422, 'validation_error', 'dry_run must be a boolean.');
    }
    $dryRun = array_key_exists('dry_run', $body) ? $body['dry_run'] : true;

    $graceSeconds = STATTIC_RUNTIME_CLEANUP_DEFAULT_GRACE_SECONDS;
    if (array_key_exists('grace_seconds', $body)) {
        if (!is_int($body['grace_seconds']) || $body['grace_seconds'] < 0 || $body['grace_seconds'] > STATTIC_RUNTIME_CLEANUP_MAX_GRACE_SECONDS) {
            _stattic_problem_response(
                422,
                'validation_error',
                'grace_seconds must be an integer between 0 and ' . STATTIC_RUNTIME_CLEANUP_MAX_GRACE_SECONDS . '.',
            );
        }
        $graceSeconds = $body['grace_seconds'];
    }

    $now = time();
    $warnings = [];
    $spaceRoot = _stattic_space_root($privateRoot, $spaceId);
    $spaceConfinement = _stattic_cleanup_resolve_space_real_root($privateRoot, $spaceId, $spaceRoot);
    if ($spaceConfinement['state'] === 'invalid') {
        _stattic_problem_response(
            409,
            'runtime_path_escape',
            'Space storage root failed confinement verification.',
        );
    }
    $spaceRealRoot = $spaceConfinement['real_root'];

    // Category 1: Space-tagged blob staging files (`space-<spaceId>-*.tmp`).
    $blobStaging = _stattic_cleanup_space_blob_staging(
        $privateRoot,
        $spaceId,
        $now,
        $graceSeconds,
        $dryRun,
        $warnings,
    );

    // Phase 1 (lock-free): inspect Space-scoped finalizer inputs, interrupted
    // versions, expired publish sessions, all 6 CAS reference roots, and CAS
    // blob candidates.
    $finalizerPlan = _stattic_cleanup_scan_finalizer_inputs(
        $privateRoot,
        $spaceId,
        $now,
        $graceSeconds,
        $warnings,
    );

    if ($spaceRealRoot === null) {
        $finalizerInputs = $dryRun
            ? $finalizerPlan['category']
            : _stattic_cleanup_execute_finalizer_inputs_locked($privateRoot, $spaceId, $finalizerPlan, $now, $graceSeconds, $warnings);
        $interruptedVersions = _stattic_cleanup_empty_category();
        $expiredPublishSessions = _stattic_cleanup_empty_category();
        $unreferencedBlobs = _stattic_cleanup_empty_category();
    } else {
        $protectedDotVersionDirs = [];
        $phase1InterruptedWarnings = [];
        $interruptedPlan = _stattic_cleanup_scan_interrupted_versions(
            $spaceRoot,
            $spaceRealRoot,
            $spaceId,
            $protectedDotVersionDirs,
            $phase1InterruptedWarnings,
        );
        if ($dryRun) {
            array_push($warnings, ...$phase1InterruptedWarnings);
        }
        $sessionsPlan = _stattic_cleanup_scan_expired_publish_sessions(
            $privateRoot,
            $spaceId,
            $spaceRealRoot,
            $now,
            $graceSeconds,
            $warnings,
        );
        $blobPlan = _stattic_cleanup_scan_unreferenced_blobs(
            $privateRoot,
            $spaceId,
            $spaceRealRoot,
            $now,
            $graceSeconds,
            $protectedDotVersionDirs,
            $warnings,
        );

        if ($dryRun) {
            $finalizerInputs = $finalizerPlan['category'];
            $interruptedVersions = $interruptedPlan['category'];
            $expiredPublishSessions = $sessionsPlan['category'];
            $unreferencedBlobs = $blobPlan['category'];
        } else {
            // Phase 2: short critical section under `space write lock`.
            // `CAS-GC LOCK_EX` is acquired only when Phase 1 found candidate
            // unreferenced blobs to delete, keeping zero-candidate runs lock-free
            // for concurrent publish PUTs and overlay repairs.
            $finalizerInputs = _stattic_cleanup_empty_category();
            $interruptedVersions = _stattic_cleanup_empty_category();
            $expiredPublishSessions = _stattic_cleanup_empty_category();
            $unreferencedBlobs = $blobPlan['ok']
                ? array_merge($blobPlan['category'], ['deleted_count' => 0, 'bytes' => 0])
                : $blobPlan['category'];

            $phase2ProtectedDotDirs = [];
            $phase2RetryDirtyDirs = null;
            $phase2VersionsRealRoot = null;

            _stattic_runtime_with_space_write_lock(
                $privateRoot,
                $spaceId,
                static function () use (
                    $privateRoot,
                    $spaceId,
                    $spaceRoot,
                    $spaceRealRoot,
                    $now,
                    $graceSeconds,
                    $finalizerPlan,
                    $interruptedPlan,
                    $sessionsPlan,
                    $blobPlan,
                    &$finalizerInputs,
                    &$interruptedVersions,
                    &$expiredPublishSessions,
                    &$unreferencedBlobs,
                    &$phase2ProtectedDotDirs,
                    &$phase2RetryDirtyDirs,
                    &$phase2VersionsRealRoot,
                    &$warnings,
                ): void {
                    $finalizerInputs = _stattic_cleanup_execute_finalizer_inputs(
                        $privateRoot,
                        $spaceId,
                        $finalizerPlan,
                        $now,
                        $graceSeconds,
                        $warnings,
                    );

                    $interruptedVersions = _stattic_cleanup_execute_interrupted_versions(
                        $spaceRoot,
                        $spaceRealRoot,
                        $spaceId,
                        $interruptedPlan,
                        $phase2ProtectedDotDirs,
                        $warnings,
                    );

                    $expiredPublishSessions = _stattic_cleanup_execute_expired_publish_sessions(
                        $privateRoot,
                        $spaceId,
                        $spaceRealRoot,
                        $sessionsPlan,
                        $now,
                        $graceSeconds,
                        $warnings,
                    );

                    if ($blobPlan['ok'] && $blobPlan['candidates'] !== []) {
                        _stattic_space_cas_gc_lock_with(
                            $privateRoot,
                            $spaceId,
                            LOCK_EX,
                            STATTIC_LOCK_WAIT,
                            _stattic_runtime_write_lock_unavailable(...),
                            static function () use (
                                $privateRoot,
                                $spaceId,
                                $spaceRealRoot,
                                $blobPlan,
                                $phase2ProtectedDotDirs,
                                $now,
                                $graceSeconds,
                                &$unreferencedBlobs,
                                &$phase2RetryDirtyDirs,
                                &$phase2VersionsRealRoot,
                                &$warnings,
                            ): void {
                                $attempt = _stattic_cleanup_execute_unreferenced_blobs_attempt(
                                    $privateRoot,
                                    $spaceId,
                                    $spaceRealRoot,
                                    $blobPlan,
                                    $phase2ProtectedDotDirs,
                                    $now,
                                    $graceSeconds,
                                    $warnings,
                                );
                                if ($attempt['status'] === 'done') {
                                    $unreferencedBlobs = $attempt['category'];
                                } else {
                                    $phase2RetryDirtyDirs = $attempt['dirty_dirs'];
                                    $phase2VersionsRealRoot = $attempt['versions_real_root'];
                                }
                            },
                        );
                    }
                },
            );

            // Rare path: > 8 version dirs mutated between Phase 1 and Phase 2.
            // Re-scan ONLY the dirty version dirs unlocked, then re-enter the
            // short critical section up to STATTIC_RUNTIME_CLEANUP_PHASE2_MAX_RETRIES times.
            $retryAttempt = 0;
            while ($phase2RetryDirtyDirs !== null && $phase2VersionsRealRoot !== null) {
                if ($retryAttempt >= STATTIC_RUNTIME_CLEANUP_PHASE2_MAX_RETRIES) {
                    $warnings[] = 'Aborted unreferenced blob cleanup: versions directory changed concurrently during cleanup.';
                    $unreferencedBlobs = array_merge($blobPlan['category'], [
                        'deleted_count' => 0,
                        'bytes' => 0,
                        'skipped_reason' => 'versions_mutating_concurrently',
                        'skipped_count' => $blobPlan['category']['skipped_count'] + count($blobPlan['candidates']),
                    ]);
                    break;
                }
                $retryAttempt += 1;
                $refresh = _stattic_cleanup_refresh_dirty_version_manifests(
                    $phase2RetryDirtyDirs,
                    $phase2VersionsRealRoot,
                    $blobPlan['version_manifests'],
                );
                if ($refresh['ok'] !== true) {
                    $warnings[] = $refresh['warning'];
                    $unreferencedBlobs = array_merge($blobPlan['category'], [
                        'deleted_count' => 0,
                        'bytes' => 0,
                        'skipped_reason' => $refresh['reason'],
                        'skipped_count' => $blobPlan['category']['skipped_count'] + count($blobPlan['candidates']),
                    ]);
                    break;
                }

                $phase2RetryDirtyDirs = null;
                $phase2VersionsRealRoot = null;
                _stattic_runtime_with_space_write_lock(
                    $privateRoot,
                    $spaceId,
                    static function () use (
                        $privateRoot,
                        $spaceId,
                        $spaceRealRoot,
                        $blobPlan,
                        $phase2ProtectedDotDirs,
                        $now,
                        $graceSeconds,
                        &$unreferencedBlobs,
                        &$phase2RetryDirtyDirs,
                        &$phase2VersionsRealRoot,
                        &$warnings,
                    ): void {
                        _stattic_space_cas_gc_lock_with(
                            $privateRoot,
                            $spaceId,
                            LOCK_EX,
                            STATTIC_LOCK_WAIT,
                            _stattic_runtime_write_lock_unavailable(...),
                            static function () use (
                                $privateRoot,
                                $spaceId,
                                $spaceRealRoot,
                                $blobPlan,
                                $phase2ProtectedDotDirs,
                                $now,
                                $graceSeconds,
                                &$unreferencedBlobs,
                                &$phase2RetryDirtyDirs,
                                &$phase2VersionsRealRoot,
                                &$warnings,
                            ): void {
                                $attempt = _stattic_cleanup_execute_unreferenced_blobs_attempt(
                                    $privateRoot,
                                    $spaceId,
                                    $spaceRealRoot,
                                    $blobPlan,
                                    $phase2ProtectedDotDirs,
                                    $now,
                                    $graceSeconds,
                                    $warnings,
                                );
                                if ($attempt['status'] === 'done') {
                                    $unreferencedBlobs = $attempt['category'];
                                } else {
                                    $phase2RetryDirtyDirs = $attempt['dirty_dirs'];
                                    $phase2VersionsRealRoot = $attempt['versions_real_root'];
                                }
                            },
                        );
                    },
                );
            }
        }
    }

    $categories = [
        'blob_staging' => $blobStaging,
        'finalizer_inputs' => $finalizerInputs,
        'interrupted_versions' => $interruptedVersions,
        'expired_publish_sessions' => $expiredPublishSessions,
        'unreferenced_blobs' => $unreferencedBlobs,
    ];

    $totals = [
        'scanned_count' => 0,
        'matched_count' => 0,
        'deleted_count' => 0,
        'bytes' => 0,
        'skipped_count' => 0,
    ];
    foreach ($categories as $category) {
        $totals['scanned_count'] += $category['scanned_count'];
        $totals['matched_count'] += $category['matched_count'];
        $totals['deleted_count'] += $category['deleted_count'];
        $totals['bytes'] += $category['bytes'];
        $totals['skipped_count'] += $category['skipped_count'];
    }

    if (!$dryRun) {
        _stattic_runtime_journal_management_diagnostic($privateRoot, $claims, [
            'event' => 'space_garbage_cleaned',
            'space_id' => $spaceId,
            'grace_seconds' => $graceSeconds,
            'deleted_count' => $totals['deleted_count'],
            'bytes' => $totals['bytes'],
            'skipped_count' => $totals['skipped_count'],
            'warning_count' => count($warnings),
        ]);
    }

    _stattic_json_response(200, [
        'space_id' => $spaceId,
        'dry_run' => $dryRun,
        'grace_seconds' => $graceSeconds,
        'checked_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
        'categories' => $categories,
        'totals' => $totals,
        'warnings' => $warnings,
    ]);
}

/**
 * @return array{scanned_count: int, matched_count: int, deleted_count: int, bytes: int, skipped_count: int, skipped_reason: ?string}
 */
function _stattic_cleanup_empty_category(?string $skippedReason = null): array
{
    return [
        'scanned_count' => 0,
        'matched_count' => 0,
        'deleted_count' => 0,
        'bytes' => 0,
        'skipped_count' => 0,
        'skipped_reason' => $skippedReason,
    ];
}

/**
 * Resolves and confines a Space's canonical storage directory to
 * `<realPrivateRoot>/spaces/<spaceId>`, rejecting symlinks and escapes.
 *
 * @return array{state: 'absent'|'present'|'invalid', real_root: ?string}
 */
function _stattic_cleanup_resolve_space_real_root(string $privateRoot, string $spaceId, string $spaceRoot): array
{
    clearstatcache(true, $spaceRoot);
    if (is_link($spaceRoot)) {
        return ['state' => 'invalid', 'real_root' => null];
    }
    if (!file_exists($spaceRoot)) {
        return _sf_path_verifiably_absent($spaceRoot)
            ? ['state' => 'absent', 'real_root' => null]
            : ['state' => 'invalid', 'real_root' => null];
    }
    if (!is_dir($spaceRoot)) {
        return ['state' => 'invalid', 'real_root' => null];
    }
    $realPrivate = _stattic_runtime_real_private_root($spaceRoot);
    $realSpace = realpath($spaceRoot);
    if (!is_string($realSpace)) {
        return ['state' => 'invalid', 'real_root' => null];
    }
    $expected = rtrim(str_replace('\\', '/', $realPrivate), '/') . '/spaces/' . $spaceId;
    $normalized = rtrim(str_replace('\\', '/', $realSpace), '/');
    if ($normalized !== $expected) {
        return ['state' => 'invalid', 'real_root' => null];
    }
    return ['state' => 'present', 'real_root' => $normalized];
}

/**
 * Verifies `$path` is not a symlink and physically resolves inside `$canonicalRoot`.
 */
function _stattic_cleanup_path_confined(string $path, string $canonicalRoot, bool $allowEqual = false): bool
{
    clearstatcache(true, $path);
    if (is_link($path)) {
        return false;
    }
    $real = realpath($path);
    if (!is_string($real)) {
        return false;
    }
    $normalized = rtrim(str_replace('\\', '/', $real), '/');
    if (!$allowEqual && $normalized === $canonicalRoot) {
        return false;
    }
    return _stattic_runtime_path_is_inside($normalized, $canonicalRoot);
}

/**
 * Validates that a relative path stays strictly inside its base directory
 * (no leading slash, no dot segments, no NUL, no backslashes).
 */
function _stattic_cleanup_safe_relative_path(mixed $value): ?string
{
    if (!is_string($value) || $value === '' || $value[0] === '/' || str_contains($value, "\0") || str_contains($value, '\\')) {
        return null;
    }
    foreach (explode('/', $value) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return null;
        }
    }
    return $value;
}

/**
 * Strictly reads a non-symlink JSON object file into a `stdClass` tree so
 * JSON objects `{}` and JSON arrays `[]` stay strictly distinct (including empty
 * containers and numeric property names like `"123"`).
 *
 * @return array{state: 'absent'|'present'|'invalid', data: ?stdClass}
 */
function _stattic_cleanup_read_strict_json_stdclass(string $path, ?int $maxBytes = null): array
{
    clearstatcache(true, $path);
    if (is_link($path)) {
        return ['state' => 'invalid', 'data' => null];
    }
    if (!file_exists($path)) {
        return _sf_path_verifiably_absent($path)
            ? ['state' => 'absent', 'data' => null]
            : ['state' => 'invalid', 'data' => null];
    }
    if (!is_file($path)) {
        return ['state' => 'invalid', 'data' => null];
    }
    if ($maxBytes !== null) {
        $size = _stattic_runtime_path_size($path);
        if ($size === null || $size > $maxBytes) {
            return ['state' => 'invalid', 'data' => null];
        }
    }
    $raw = _sf_read_racing($path);
    if ($raw === null) {
        return ['state' => 'absent', 'data' => null];
    }
    if (!is_string($raw)) {
        return ['state' => 'invalid', 'data' => null];
    }
    $trimmed = ltrim($raw);
    if ($trimmed === '' || $trimmed[0] !== '{') {
        return ['state' => 'invalid', 'data' => null];
    }
    try {
        $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return ['state' => 'invalid', 'data' => null];
    }
    if (!($decoded instanceof stdClass)) {
        return ['state' => 'invalid', 'data' => null];
    }
    return ['state' => 'present', 'data' => $decoded];
}

/**
 * Strictly reads a non-symlink JSON object file.
 * Distinguishes true ENOENT (`absent`) from unreadable, symlinked, corrupt,
 * JSON `null`, scalar, or JSON array (`invalid`).
 *
 * @return array{state: 'absent'|'present'|'invalid', data: ?array}
 */
function _stattic_cleanup_read_strict_json_object(string $path, ?int $maxBytes = null): array
{
    clearstatcache(true, $path);
    if (is_link($path)) {
        return ['state' => 'invalid', 'data' => null];
    }
    if (!file_exists($path)) {
        return _sf_path_verifiably_absent($path)
            ? ['state' => 'absent', 'data' => null]
            : ['state' => 'invalid', 'data' => null];
    }
    if (!is_file($path)) {
        return ['state' => 'invalid', 'data' => null];
    }
    if ($maxBytes !== null) {
        $size = _stattic_runtime_path_size($path);
        if ($size === null || $size > $maxBytes) {
            return ['state' => 'invalid', 'data' => null];
        }
    }
    $raw = _sf_read_racing($path);
    if ($raw === null) {
        return ['state' => 'absent', 'data' => null];
    }
    if (!is_string($raw)) {
        return ['state' => 'invalid', 'data' => null];
    }
    $trimmed = ltrim($raw);
    if ($trimmed === '' || $trimmed[0] !== '{') {
        return ['state' => 'invalid', 'data' => null];
    }
    $decoded = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return ['state' => 'invalid', 'data' => null];
    }
    return ['state' => 'present', 'data' => $decoded];
}

/**
 * Measures bytes of a file or directory without following symlinks.
 * When `$uniqueLinksOnly` is true, counts only files with `nlink === 1` so
 * hardlinked CAS entries do not overstate reclaimable disk space.
 */
function _stattic_cleanup_path_bytes(string $path, bool $uniqueLinksOnly = false): int
{
    if (is_link($path)) {
        return 0;
    }
    if (is_file($path)) {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!is_array($stat)) {
            return 0;
        }
        if ($uniqueLinksOnly && (int) ($stat['nlink'] ?? 0) !== 1) {
            return 0;
        }
        return (int) ($stat['size'] ?? 0);
    }
    if (!is_dir($path)) {
        return 0;
    }
    $total = 0;
    $stack = [$path];
    while ($stack !== []) {
        $dir = array_pop($stack);
        $entries = _stattic_runtime_directory_entries($dir);
        if (!is_array($entries)) {
            continue;
        }
        foreach ($entries as $entry) {
            if (is_link($entry)) {
                continue;
            }
            if (is_dir($entry)) {
                $stack[] = $entry;
                continue;
            }
            if (is_file($entry)) {
                clearstatcache(true, $entry);
                $stat = @lstat($entry);
                if (!is_array($stat)) {
                    continue;
                }
                if ($uniqueLinksOnly && (int) ($stat['nlink'] ?? 0) !== 1) {
                    continue;
                }
                $total += (int) ($stat['size'] ?? 0);
            }
        }
    }
    return $total;
}

/**
 * Returns reclaimable bytes for a regular file: only `nlink === 1` files free
 * disk blocks on unlink (hardlinked files report 0 reclaimable bytes).
 */
function _stattic_cleanup_file_reclaimable_bytes(string $path): int
{
    clearstatcache(true, $path);
    $stat = @lstat($path);
    if (!is_array($stat)) {
        return 0;
    }
    return (int) ($stat['nlink'] ?? 0) === 1 ? (int) ($stat['size'] ?? 0) : 0;
}

/**
 * Unlinks a file and distinguishes a true unlink by this call (`deleted`) from
 * a concurrent removal (`absent`) vs an actual failure (`failed`), so receipts
 * never credit files removed by another caller.
 *
 * @return 'deleted'|'absent'|'failed'
 */
function _stattic_cleanup_unlink_exact(string $path): string
{
    if (@unlink($path)) {
        return 'deleted';
    }
    clearstatcache(true, $path);
    if (!file_exists($path) && !is_link($path) && _sf_path_verifiably_absent($path)) {
        return 'absent';
    }
    return 'failed';
}

/**
 * Category 1: Space-tagged blob staging files (`space+<spaceId>+*.tmp`) in
 * `runtime/blob-staging/`. Never touches untagged files or other Spaces' files.
 *
 * @param list<string> $warnings
 * @return array{scanned_count: int, matched_count: int, deleted_count: int, bytes: int, skipped_count: int, skipped_reason: ?string}
 */
function _stattic_cleanup_space_blob_staging(
    string $privateRoot,
    string $spaceId,
    int $now,
    int $graceSeconds,
    bool $dryRun,
    array &$warnings,
): array {
    $result = _stattic_cleanup_empty_category();
    $root = $privateRoot . '/runtime/blob-staging';
    clearstatcache(true, $root);
    if (is_link($root)) {
        $result['skipped_reason'] = 'directory_symlinked';
        $warnings[] = 'Skipped blob staging: directory is a symlink.';
        return $result;
    }
    $entries = _stattic_runtime_directory_entries($root);
    if ($entries === null) {
        $result['skipped_reason'] = 'directory_unreadable';
        $warnings[] = 'Skipped blob staging: directory could not be enumerated.';
        return $result;
    }
    if ($entries === []) {
        return $result;
    }

    $realStagingRoot = realpath($root);
    if (!is_string($realStagingRoot)) {
        $result['skipped_reason'] = 'directory_unreadable';
        $warnings[] = 'Skipped blob staging: directory path could not be resolved.';
        return $result;
    }
    $realStagingRoot = rtrim(str_replace('\\', '/', $realStagingRoot), '/');

    // Use `+` delimiter because `_stattic_id_valid` restricts IDs to [A-Za-z0-9._-],
    // preventing prefix collisions such as `spc-alpha` matching `spc-alpha-beta`.
    $prefix = 'space+' . $spaceId . '+';
    $cutoff = $now - $graceSeconds;

    foreach ($entries as $path) {
        $base = basename($path);
        if (
            str_starts_with($base, '.')
            || str_ends_with($base, '.lock')
            || !str_starts_with($base, $prefix)
            || !str_ends_with($base, '.tmp')
        ) {
            continue;
        }
        if (is_link($path) || !is_file($path)) {
            continue;
        }
        if (!_stattic_cleanup_path_confined($path, $realStagingRoot)) {
            continue;
        }

        $result['scanned_count'] += 1;
        clearstatcache(true, $path);
        $mtime = @filemtime($path);
        if ($mtime === false || $mtime >= $cutoff) {
            $result['skipped_count'] += 1;
            continue;
        }

        $size = _stattic_cleanup_file_reclaimable_bytes($path);
        $result['matched_count'] += 1;
        if ($dryRun) {
            $result['bytes'] += $size;
            continue;
        }

        _stattic_runtime_assert_private_path($path);
        clearstatcache(true, $path);
        $recheckedMtime = @filemtime($path);
        if ($recheckedMtime === false || $recheckedMtime >= $cutoff) {
            $result['skipped_count'] += 1;
            continue;
        }
        $recheckedSize = _stattic_cleanup_file_reclaimable_bytes($path);

        $unlinkOutcome = _stattic_cleanup_unlink_exact($path);
        if ($unlinkOutcome === 'deleted') {
            $result['deleted_count'] += 1;
            $result['bytes'] += $recheckedSize;
        } elseif ($unlinkOutcome === 'failed') {
            $result['skipped_count'] += 1;
            $warnings[] = 'Could not remove stale blob staging file ' . $base . '.';
        } else {
            $result['skipped_count'] += 1;
        }
    }

    return $result;
}

/**
 * Category 2 (Phase 1): Scans `runtime/finalizer-inputs/*.json` and selects
 * ONLY envelopes whose strictly parsed JSON explicitly names this `$spaceId`.
 *
 * @param list<string> $warnings
 * @return array{category: array, candidates: list<array{path: string, base: string, size: int}>, real_root: ?string}
 */
function _stattic_cleanup_scan_finalizer_inputs(
    string $privateRoot,
    string $spaceId,
    int $now,
    int $graceSeconds,
    array &$warnings,
): array {
    $category = _stattic_cleanup_empty_category();
    $root = $privateRoot . '/runtime/finalizer-inputs';
    clearstatcache(true, $root);
    if (is_link($root)) {
        $category['skipped_reason'] = 'directory_symlinked';
        $warnings[] = 'Skipped finalizer inputs: directory is a symlink.';
        return ['category' => $category, 'candidates' => [], 'real_root' => null];
    }
    $entries = _stattic_runtime_directory_entries($root);
    if ($entries === null) {
        $category['skipped_reason'] = 'directory_unreadable';
        $warnings[] = 'Skipped finalizer inputs: directory could not be enumerated.';
        return ['category' => $category, 'candidates' => [], 'real_root' => null];
    }
    if ($entries === []) {
        return ['category' => $category, 'candidates' => [], 'real_root' => null];
    }
    $realRoot = realpath($root);
    if (!is_string($realRoot)) {
        $category['skipped_reason'] = 'directory_unreadable';
        $warnings[] = 'Skipped finalizer inputs: directory path could not be resolved.';
        return ['category' => $category, 'candidates' => [], 'real_root' => null];
    }
    $realRoot = rtrim(str_replace('\\', '/', $realRoot), '/');

    $cutoff = $now - $graceSeconds;
    $candidates = [];

    foreach ($entries as $path) {
        $base = basename($path);
        if (str_starts_with($base, '.') || str_ends_with($base, '.lock') || !str_ends_with($base, '.json')) {
            continue;
        }
        if (is_link($path) || !is_file($path) || !_stattic_cleanup_path_confined($path, $realRoot)) {
            continue;
        }

        // Parse envelope strictly to verify ownership by THIS Space.
        $parsed = _stattic_cleanup_read_strict_json_object($path, STATTIC_RUNTIME_PHP_LANE_BODY_MAX_BYTES);
        if ($parsed['state'] !== 'present' || !is_array($parsed['data'])) {
            continue;
        }
        $envelopeSpaceId = $parsed['data']['spaceId'] ?? $parsed['data']['space_id'] ?? null;
        if (!is_string($envelopeSpaceId) || $envelopeSpaceId !== $spaceId) {
            continue;
        }

        $category['scanned_count'] += 1;
        clearstatcache(true, $path);
        $mtime = @filemtime($path);
        if ($mtime === false || $mtime >= $cutoff) {
            $category['skipped_count'] += 1;
            continue;
        }

        $size = _stattic_cleanup_file_reclaimable_bytes($path);
        $category['matched_count'] += 1;
        $category['bytes'] += $size;
        $candidates[] = ['path' => $path, 'base' => $base, 'size' => $size];
    }

    return ['category' => $category, 'candidates' => $candidates, 'real_root' => $realRoot];
}

/**
 * Category 2 (Phase 2, when Space root is absent so Phase 2 lock is taken only for finalizer inputs).
 *
 * @param list<string> $warnings
 */
function _stattic_cleanup_execute_finalizer_inputs_locked(
    string $privateRoot,
    string $spaceId,
    array $plan,
    int $now,
    int $graceSeconds,
    array &$warnings,
): array {
    if ($plan['candidates'] === []) {
        $category = $plan['category'];
        $category['bytes'] = 0;
        return $category;
    }
    $result = _stattic_cleanup_empty_category();
    _stattic_runtime_with_space_write_lock(
        $privateRoot,
        $spaceId,
        static function () use ($privateRoot, $spaceId, $plan, $now, $graceSeconds, &$result, &$warnings): void {
            $result = _stattic_cleanup_execute_finalizer_inputs($privateRoot, $spaceId, $plan, $now, $graceSeconds, $warnings);
        },
    );
    return $result;
}

/**
 * Category 2 (Phase 2): Executes unlinks under `lock = 'space'` after
 * re-verifying envelope ownership and mtime.
 *
 * @param list<string> $warnings
 */
function _stattic_cleanup_execute_finalizer_inputs(
    string $privateRoot,
    string $spaceId,
    array $plan,
    int $now,
    int $graceSeconds,
    array &$warnings,
): array {
    unset($privateRoot);
    $category = $plan['category'];
    $category['deleted_count'] = 0;
    $category['bytes'] = 0;
    if ($plan['real_root'] === null || $plan['candidates'] === []) {
        return $category;
    }

    $realRoot = $plan['real_root'];
    $cutoff = $now - $graceSeconds;

    foreach ($plan['candidates'] as $candidate) {
        $path = $candidate['path'];
        $base = $candidate['base'];
        if (!_stattic_cleanup_path_confined($path, $realRoot)) {
            $category['skipped_count'] += 1;
            continue;
        }
        $parsed = _stattic_cleanup_read_strict_json_object($path, STATTIC_RUNTIME_PHP_LANE_BODY_MAX_BYTES);
        if ($parsed['state'] === 'absent') {
            continue;
        }
        if ($parsed['state'] !== 'present' || !is_array($parsed['data'])) {
            $category['skipped_count'] += 1;
            continue;
        }
        $envelopeSpaceId = $parsed['data']['spaceId'] ?? $parsed['data']['space_id'] ?? null;
        if (!is_string($envelopeSpaceId) || $envelopeSpaceId !== $spaceId) {
            $category['skipped_count'] += 1;
            continue;
        }
        clearstatcache(true, $path);
        $mtime = @filemtime($path);
        if ($mtime === false || $mtime >= $cutoff) {
            $category['skipped_count'] += 1;
            continue;
        }
        $size = _stattic_cleanup_file_reclaimable_bytes($path);
        _stattic_runtime_assert_private_path($path);
        $unlinkOutcome = _stattic_cleanup_unlink_exact($path);
        if ($unlinkOutcome === 'deleted') {
            $category['deleted_count'] += 1;
            $category['bytes'] += $size;
        } elseif ($unlinkOutcome === 'failed') {
            $category['skipped_count'] += 1;
            $warnings[] = 'Could not remove stale finalizer input ' . $base . '.';
        } else {
            $category['skipped_count'] += 1;
        }
    }

    return $category;
}

/**
 * Validates one `ObjectIdentity` record (`stdClass`) inside an embedded v1
 * `FileCatalog` (`crates/stattic-runtime-core/src/catalog.rs`).
 */
function _stattic_cleanup_valid_object_identity(mixed $value): bool
{
    if (!($value instanceof stdClass)) {
        return false;
    }
    $sha = $value->sha256 ?? null;
    $size = $value->size ?? null;
    $contentType = $value->contentType ?? null;
    return _stattic_is_sha256_hex($sha)
        && is_int($size)
        && $size >= 0
        && is_string($contentType)
        && $contentType !== '';
}

/**
 * Strictly validates an embedded v1 `FileCatalog` (`stdClass`) so JSON arrays
 * like `paths: []` or malformed optional digests like `pipelineContextDigest: {}`
 * are rejected while valid numeric filenames like `"123"` pass cleanly.
 */
function _stattic_cleanup_valid_catalog(mixed $catalog, string $spaceId, string $versionId): bool
{
    if (
        !($catalog instanceof stdClass)
        || ($catalog->format ?? null) !== STATTIC_RUNTIME_VERSION_CATALOG_FORMAT
        || ($catalog->spaceId ?? null) !== $spaceId
        || ($catalog->versionId ?? null) !== $versionId
        || !is_string($catalog->servingDigest ?? null)
        || $catalog->servingDigest === ''
        || !property_exists($catalog, 'paths')
        || !($catalog->paths instanceof stdClass)
    ) {
        return false;
    }

    foreach (get_object_vars($catalog->paths) as $pathKey => $entry) {
        // Note: PHP casts integer-string object property names like `"123"` to int
        // keys in get_object_vars(), while `instanceof stdClass` above already proved
        // the JSON container was `{...}` and never `[...]`.
        if ((string) $pathKey === '' || !($entry instanceof stdClass)) {
            return false;
        }
        if (!property_exists($entry, 'public') || !is_bool($entry->public)) {
            return false;
        }
        if (!property_exists($entry, 'source') || !_stattic_cleanup_valid_object_identity($entry->source)) {
            return false;
        }
        if (!property_exists($entry, 'served')) {
            return false;
        }
        if ($entry->served !== null && !_stattic_cleanup_valid_object_identity($entry->served)) {
            return false;
        }
    }

    if (property_exists($catalog, 'variants')) {
        if (!($catalog->variants instanceof stdClass)) {
            return false;
        }
        foreach (get_object_vars($catalog->variants) as $routeName => $routePaths) {
            if ((string) $routeName === '' || !($routePaths instanceof stdClass)) {
                return false;
            }
            foreach (get_object_vars($routePaths) as $variantPath => $identity) {
                if ((string) $variantPath === '' || !_stattic_cleanup_valid_object_identity($identity)) {
                    return false;
                }
            }
        }
    }

    if (property_exists($catalog, 'templatePaths')) {
        if (!is_array($catalog->templatePaths) || !array_is_list($catalog->templatePaths)) {
            return false;
        }
        foreach ($catalog->templatePaths as $templatePath) {
            if (!is_string($templatePath) || $templatePath === '') {
                return false;
            }
        }
    }

    if (property_exists($catalog, 'generatedAt') && !is_string($catalog->generatedAt)) {
        return false;
    }

    $optionalDigestFields = [
        'pipelineContextDigest',
        'cookieScanPolicyDigest',
        'secretScanPolicyDigest',
        'hygieneScanPolicyDigest',
        'decompressionScanPolicyDigest',
    ];
    foreach ($optionalDigestFields as $field) {
        if (property_exists($catalog, $field) && $catalog->$field !== null && !is_string($catalog->$field)) {
            return false;
        }
    }

    return true;
}

/**
 * Loads a verified, confined `root-<16hex>.php` artifact in isolated scope.
 */
function _stattic_cleanup_load_verified_php_artifact(string $path): mixed
{
    try {
        return (static fn (string $file): mixed => include $file)($path);
    } catch (Throwable) {
        return null;
    }
}

/**
 * Verifies a content-addressed PHP artifact (`root-<16hex>.php`,
 * `responses-(<2hex>-)?<16hex>.php`, `overlay-<16hex>.php`):
 * non-symlink, confined regular file, non-empty, starts with `<?php`,
 * and its SHA-256 prefix matches the 16-hex hash embedded in its filename.
 */
function _stattic_cleanup_verify_php_artifact(string $path, string $realParentRoot, string $filenamePattern): bool
{
    clearstatcache(true, $path);
    if (
        is_link($path)
        || !is_file($path)
        || !is_readable($path)
        || !_stattic_cleanup_path_confined($path, $realParentRoot)
    ) {
        return false;
    }
    $base = basename($path);
    if (preg_match($filenamePattern, $base, $matches) !== 1 || !isset($matches[1])) {
        return false;
    }
    $size = @filesize($path);
    if (!is_int($size) || $size <= 0) {
        return false;
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) {
        return false;
    }
    $prefix = @fread($handle, 5);
    @fclose($handle);
    if (!is_string($prefix) || $prefix !== '<?php') {
        return false;
    }
    $digest = @hash_file('sha256', $path);
    if (!is_string($digest) || strlen($digest) !== 64) {
        return false;
    }
    return substr($digest, 0, STATTIC_RUNTIME_ARTIFACT_HASH_PREFIX_LEN) === $matches[1];
}

/**
 * Mirrors native finalize replay checks (site_finalize.rs::existing_finalize_output):
 * proves replacement `versions/<versionId>` has valid metadata.json (matching
 * spaceId/versionId, strictly valid embedded v1 catalog, non-empty tables with
 * non-empty hash-verified PHP artifacts) AND valid root.json pointing to a
 * non-empty hash-verified PHP root artifact whose base `tables` and any channel
 * `route_tables` all pass artifact integrity verification.
 */
function _stattic_cleanup_replacement_version_valid(
    string $spaceRealRoot,
    string $spaceId,
    string $versionId,
    string $versionDir,
): bool {
    if (is_link($versionDir) || !is_dir($versionDir)) {
        return false;
    }
    $versionsRealRoot = $spaceRealRoot . '/versions';
    if (!_stattic_cleanup_path_confined($versionDir, $versionsRealRoot)) {
        return false;
    }
    $versionRealRoot = realpath($versionDir);
    if (!is_string($versionRealRoot)) {
        return false;
    }
    $versionRealRoot = rtrim(str_replace('\\', '/', $versionRealRoot), '/');

    $metadataRead = _stattic_cleanup_read_strict_json_stdclass(
        $versionDir . '/metadata.json',
        STATTIC_RUNTIME_VERSION_CATALOG_MAX_BYTES,
    );
    if ($metadataRead['state'] !== 'present' || !($metadataRead['data'] instanceof stdClass)) {
        return false;
    }
    $metadata = $metadataRead['data'];
    if (($metadata->spaceId ?? null) !== $spaceId || ($metadata->versionId ?? null) !== $versionId) {
        return false;
    }

    $catalogKey = STATTIC_RUNTIME_VERSION_CATALOG_KEY;
    if (!property_exists($metadata, $catalogKey) || !_stattic_cleanup_valid_catalog($metadata->$catalogKey, $spaceId, $versionId)) {
        return false;
    }

    if (!property_exists($metadata, 'tables') || !($metadata->tables instanceof stdClass)) {
        return false;
    }
    $metadataTables = get_object_vars($metadata->tables);
    if ($metadataTables === []) {
        return false;
    }
    $tablePattern = '/^' . preg_quote(STATTIC_RUNTIME_RESPONSE_TABLE_BASENAME, '/') . '-(?:[0-9a-f]{2}-)?([0-9a-f]{' . STATTIC_RUNTIME_ARTIFACT_HASH_PREFIX_LEN . '})\.php$/';
    $verifiedTables = [];
    $verifyTableFile = static function (mixed $tableRel) use ($versionDir, $versionRealRoot, $tablePattern, &$verifiedTables): bool {
        $safeRel = _stattic_cleanup_safe_relative_path($tableRel);
        if ($safeRel === null) {
            return false;
        }
        if (isset($verifiedTables[$safeRel])) {
            return true;
        }
        $tablePath = $versionDir . '/' . $safeRel;
        if (!_stattic_cleanup_verify_php_artifact($tablePath, $versionRealRoot, $tablePattern)) {
            return false;
        }
        $verifiedTables[$safeRel] = true;
        return true;
    };

    foreach ($metadataTables as $tableRel) {
        if (!$verifyTableFile($tableRel)) {
            return false;
        }
    }

    $rootRead = _stattic_cleanup_read_strict_json_object(
        $versionDir . '/' . STATTIC_RUNTIME_VERSION_ROOT_POINTER_FILE,
        65536,
    );
    if ($rootRead['state'] !== 'present' || !is_array($rootRead['data'])) {
        return false;
    }
    $rootRel = _stattic_cleanup_safe_relative_path($rootRead['data']['root'] ?? null);
    if ($rootRel === null) {
        return false;
    }
    $rootArtifactPath = $versionDir . '/' . $rootRel;
    $rootPattern = '/^' . preg_quote(STATTIC_RUNTIME_VERSION_ROOT_BASENAME, '/') . '-([0-9a-f]{' . STATTIC_RUNTIME_ARTIFACT_HASH_PREFIX_LEN . '})\.php$/';
    if (!_stattic_cleanup_verify_php_artifact($rootArtifactPath, $versionRealRoot, $rootPattern)) {
        return false;
    }

    // Load the hash-verified root artifact and verify every base and channel-specific
    // response table it names (e.g. `route_tables` read by serve.php:1033).
    $rootData = _stattic_cleanup_load_verified_php_artifact($rootArtifactPath);
    if (
        !is_array($rootData)
        || !_stattic_v4_schema_valid($rootData['schema'] ?? null)
        || !is_array($rootData['tables'] ?? null)
        || $rootData['tables'] === []
    ) {
        return false;
    }
    foreach ($rootData['tables'] as $tableRel) {
        if (!$verifyTableFile($tableRel)) {
            return false;
        }
    }
    if (array_key_exists('route_tables', $rootData)) {
        if (!is_array($rootData['route_tables'])) {
            return false;
        }
        foreach ($rootData['route_tables'] as $routeName => $channelTables) {
            if (!is_string($routeName) || $routeName === '' || !is_array($channelTables) || $channelTables === []) {
                return false;
            }
            foreach ($channelTables as $tableRel) {
                if (!$verifyTableFile($tableRel)) {
                    return false;
                }
            }
        }
    }

    return true;
}

/**
 * Classifies an interrupted version dot-directory name, or null if not one of
 * the three known Rust finalize staging/backup patterns.
 *
 * @return array{kind: 'rust_failed'|'rust_finalizing'|'rust_previous', version_id: string}|null
 */
function _stattic_cleanup_classify_interrupted_dir(string $base): ?array
{
    if (preg_match('/^\.([^\/]+)\.rust-failed-[A-Za-z0-9_-]+$/', $base, $matches) === 1) {
        return ['kind' => 'rust_failed', 'version_id' => $matches[1]];
    }
    if (preg_match('/^\.([^\/]+)\.rust-finalizing$/', $base, $matches) === 1) {
        return ['kind' => 'rust_finalizing', 'version_id' => $matches[1]];
    }
    if (preg_match('/^\.([^\/]+)\.rust-previous$/', $base, $matches) === 1) {
        return ['kind' => 'rust_previous', 'version_id' => $matches[1]];
    }
    return null;
}

/**
 * Category 3 (Phase 1): Scans interrupted version directories without holding locks.
 *
 * @param list<string> $protectedDotVersionDirs
 * @param list<string> $warnings
 * @return array{category: array, candidates: list<array{path: string, base: string, kind: string, version_id: string, bytes: int}>}
 */
function _stattic_cleanup_scan_interrupted_versions(
    string $spaceRoot,
    string $spaceRealRoot,
    string $spaceId,
    array &$protectedDotVersionDirs,
    array &$warnings,
): array {
    $category = _stattic_cleanup_empty_category();
    $versionsRoot = $spaceRoot . '/versions';
    clearstatcache(true, $versionsRoot);
    if (is_link($versionsRoot)) {
        $category['skipped_reason'] = 'directory_symlinked';
        $warnings[] = 'Skipped interrupted versions: versions directory is a symlink.';
        return ['category' => $category, 'candidates' => []];
    }
    $entries = _stattic_runtime_directory_entries($versionsRoot);
    if ($entries === null) {
        $category['skipped_reason'] = 'directory_unreadable';
        $warnings[] = 'Skipped interrupted versions: versions directory could not be enumerated.';
        return ['category' => $category, 'candidates' => []];
    }

    $candidates = [];
    foreach ($entries as $path) {
        $base = basename($path);
        if (!str_starts_with($base, '.') || is_link($path) || !is_dir($path)) {
            continue;
        }
        $classified = _stattic_cleanup_classify_interrupted_dir($base);
        if ($classified === null) {
            continue;
        }
        $kind = $classified['kind'];
        $versionId = $classified['version_id'];

        $category['scanned_count'] += 1;
        if (!_stattic_runtime_id_valid($versionId)) {
            $category['skipped_count'] += 1;
            $warnings[] = 'Skipped interrupted version directory ' . $base . ' with invalid version id.';
            continue;
        }
        if (!_stattic_cleanup_path_confined($path, $spaceRealRoot . '/versions')) {
            $category['skipped_count'] += 1;
            $warnings[] = 'Skipped interrupted version directory ' . $base . ' outside Space storage.';
            continue;
        }

        if ($kind === 'rust_previous') {
            $sibling = $versionsRoot . '/' . $versionId;
            if (!_stattic_cleanup_replacement_version_valid($spaceRealRoot, $spaceId, $versionId, $sibling)) {
                $protectedDotVersionDirs[] = $path;
                $category['skipped_count'] += 1;
                $warnings[] = 'Preserved ' . $base . ' because replacement version ' . $versionId . ' is absent or failed integrity validation.';
                continue;
            }
        }

        // Count only uniquely-linked (`nlink === 1`) bytes as reclaimable space.
        $bytes = _stattic_cleanup_path_bytes($path, true);
        $category['matched_count'] += 1;
        $category['bytes'] += $bytes;
        $candidates[] = [
            'path' => $path,
            'base' => $base,
            'kind' => $kind,
            'version_id' => $versionId,
            'bytes' => $bytes,
        ];
    }

    return ['category' => $category, 'candidates' => $candidates];
}

/**
 * Category 3 (Phase 2): Re-validates interrupted version dirs under `lock = 'space'`
 * and removes them.
 *
 * @param list<string> $protectedDotVersionDirs
 * @param list<string> $warnings
 */
function _stattic_cleanup_execute_interrupted_versions(
    string $spaceRoot,
    string $spaceRealRoot,
    string $spaceId,
    array $plan,
    array &$protectedDotVersionDirs,
    array &$warnings,
): array {
    // Re-scan under the space write lock so Phase 2 sees the authoritative
    // state of versions/ (including any protected .rust-previous dirs).
    $freshPlan = _stattic_cleanup_scan_interrupted_versions(
        $spaceRoot,
        $spaceRealRoot,
        $spaceId,
        $protectedDotVersionDirs,
        $warnings,
    );
    unset($plan);
    $category = $freshPlan['category'];
    $category['deleted_count'] = 0;
    $category['bytes'] = 0;

    foreach ($freshPlan['candidates'] as $candidate) {
        $path = $candidate['path'];
        $base = $candidate['base'];
        if (!_stattic_cleanup_path_confined($path, $spaceRealRoot . '/versions')) {
            $category['skipped_count'] += 1;
            continue;
        }
        if ($candidate['kind'] === 'rust_previous') {
            $sibling = $spaceRoot . '/versions/' . $candidate['version_id'];
            if (!_stattic_cleanup_replacement_version_valid($spaceRealRoot, $spaceId, $candidate['version_id'], $sibling)) {
                $protectedDotVersionDirs[] = $path;
                $category['skipped_count'] += 1;
                $warnings[] = 'Preserved ' . $base . ' because replacement version ' . $candidate['version_id'] . ' failed integrity validation.';
                continue;
            }
        }

        _stattic_runtime_rm_recursive($path);
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            $category['deleted_count'] += 1;
            $category['bytes'] += $candidate['bytes'];
        } else {
            if ($candidate['kind'] === 'rust_previous') {
                $protectedDotVersionDirs[] = $path;
            }
            $category['skipped_count'] += 1;
            $warnings[] = 'Could not remove interrupted version directory ' . $base . '.';
        }
    }

    return $category;
}

/**
 * Determines whether a publish session is expired AND past the full credential
 * retention floor (`max($graceSeconds, 1200)` past `max(expires_at, released_at, created_at, filemtime)`).
 */
function _stattic_cleanup_session_eligible_for_delete(
    array $session,
    string $sessionPath,
    int $now,
    int $graceSeconds,
): bool {
    $expiresAt = _stattic_record_store_timestamp($session['expires_at'] ?? null);
    if ($expiresAt === null || $expiresAt >= $now) {
        return false;
    }
    clearstatcache(true, $sessionPath);
    $fileMtime = @filemtime($sessionPath);
    if ($fileMtime === false) {
        return false;
    }
    $timestamps = [$expiresAt, $fileMtime];
    $releasedAt = _stattic_record_store_timestamp($session['released_at'] ?? null);
    if ($releasedAt !== null) {
        $timestamps[] = $releasedAt;
    }
    $createdAt = _stattic_record_store_timestamp($session['created_at'] ?? null);
    if ($createdAt !== null) {
        $timestamps[] = $createdAt;
    }
    $anchor = max($timestamps);
    $retentionFloor = max($graceSeconds, STATTIC_RUNTIME_CLEANUP_SESSION_MIN_RETENTION_SECONDS);
    return $anchor < $now - $retentionFloor;
}

/**
 * Category 4 (Phase 1): Scans expired publish sessions without holding locks.
 *
 * @param list<string> $warnings
 * @return array{category: array, candidate_ids: list<string>}
 */
function _stattic_cleanup_scan_expired_publish_sessions(
    string $privateRoot,
    string $spaceId,
    string $spaceRealRoot,
    int $now,
    int $graceSeconds,
    array &$warnings,
): array {
    $category = _stattic_cleanup_empty_category();
    $sessionsStore = _stattic_runtime_publish_sessions_store($privateRoot, $spaceId);
    $pinsStore = _stattic_runtime_publish_pins_store($privateRoot, $spaceId);
    $indexStore = _stattic_runtime_publish_session_index_store($privateRoot, $spaceId);

    clearstatcache(true, $sessionsStore['root']);
    if (is_link($sessionsStore['root'])) {
        $category['skipped_reason'] = 'directory_symlinked';
        $warnings[] = 'Skipped expired publish sessions: publish-sessions directory is a symlink.';
        return ['category' => $category, 'candidate_ids' => []];
    }

    $ids = _stattic_record_store_ids_strict($sessionsStore);
    if ($ids === null) {
        $category['skipped_reason'] = 'directory_unreadable';
        $warnings[] = 'Skipped expired publish sessions: publish-sessions directory could not be enumerated.';
        return ['category' => $category, 'candidate_ids' => []];
    }

    $candidateIds = [];
    foreach ($ids as $uploadId) {
        $category['scanned_count'] += 1;
        if (!_stattic_runtime_id_valid($uploadId)) {
            $category['skipped_count'] += 1;
            $warnings[] = 'Skipped publish session record with invalid id ' . $uploadId . '.';
            continue;
        }
        $sessionPath = _stattic_record_store_path($sessionsStore, $uploadId);
        if (is_link($sessionPath) || !_stattic_cleanup_path_confined($sessionPath, $spaceRealRoot)) {
            $category['skipped_count'] += 1;
            $warnings[] = 'Skipped publish session ' . $uploadId . ' outside Space storage.';
            continue;
        }

        $read = _stattic_cleanup_read_strict_json_object($sessionPath, STATTIC_RUNTIME_CLEANUP_SESSION_MAX_BYTES);
        if ($read['state'] === 'absent') {
            continue;
        }
        if ($read['state'] !== 'present' || !is_array($read['data'])) {
            $category['skipped_count'] += 1;
            $warnings[] = 'Skipped unreadable publish session ' . $uploadId . '.';
            continue;
        }

        $session = $read['data'];
        $expiresAt = _stattic_record_store_timestamp($session['expires_at'] ?? null);
        if ($expiresAt === null) {
            $category['skipped_count'] += 1;
            continue;
        }
        if ($expiresAt >= $now) {
            // Active session — not garbage, scanned only.
            continue;
        }
        if (!_stattic_cleanup_session_eligible_for_delete($session, $sessionPath, $now, $graceSeconds)) {
            // Expired/released within credential-retention window -> keep!
            $category['skipped_count'] += 1;
            continue;
        }

        $pinId = _stattic_runtime_publish_pin_id($uploadId);
        $pinPath = _stattic_record_store_path($pinsStore, $pinId);
        $bytes = _stattic_cleanup_file_reclaimable_bytes($sessionPath);
        if (!is_link($pinPath) && is_file($pinPath) && _stattic_cleanup_path_confined($pinPath, $spaceRealRoot)) {
            $bytes += _stattic_cleanup_file_reclaimable_bytes($pinPath);
        }

        $versionId = $session['version_id'] ?? null;
        if (is_string($versionId) && _stattic_runtime_id_valid($versionId)) {
            $indexPath = _stattic_record_store_path($indexStore, $versionId);
            if (!is_link($indexPath) && is_file($indexPath) && _stattic_cleanup_path_confined($indexPath, $spaceRealRoot)) {
                $pointerRead = _stattic_cleanup_read_strict_json_object($indexPath, 16384);
                if ($pointerRead['state'] === 'present' && ($pointerRead['data']['upload_id'] ?? null) === $uploadId) {
                    $bytes += _stattic_cleanup_file_reclaimable_bytes($indexPath);
                }
            }
        }

        $category['matched_count'] += 1;
        $category['bytes'] += $bytes;
        $candidateIds[] = $uploadId;
    }

    return ['category' => $category, 'candidate_ids' => $candidateIds];
}

/**
 * Category 4 (Phase 2): Re-verifies expired sessions under each session's
 * stripe lock, atomically compare-and-removes version-index under the index
 * store's stripe lock, and verifies every unlink succeeded before crediting receipt.
 *
 * @param list<string> $warnings
 */
function _stattic_cleanup_execute_expired_publish_sessions(
    string $privateRoot,
    string $spaceId,
    string $spaceRealRoot,
    array $plan,
    int $now,
    int $graceSeconds,
    array &$warnings,
): array {
    $category = $plan['category'];
    $category['deleted_count'] = 0;
    $category['bytes'] = 0;
    if ($plan['candidate_ids'] === []) {
        return $category;
    }

    $sessionsStore = _stattic_runtime_publish_sessions_store($privateRoot, $spaceId);
    $pinsStore = _stattic_runtime_publish_pins_store($privateRoot, $spaceId);
    $indexStore = _stattic_runtime_publish_session_index_store($privateRoot, $spaceId);

    foreach ($plan['candidate_ids'] as $uploadId) {
        $sessionPath = _stattic_record_store_path($sessionsStore, $uploadId);
        $pinId = _stattic_runtime_publish_pin_id($uploadId);
        $pinPath = _stattic_record_store_path($pinsStore, $pinId);

        $outcome = _stattic_record_store_mutate(
            $sessionsStore,
            $uploadId,
            static function (?array $_ignored) use (
                $uploadId,
                $sessionPath,
                $pinPath,
                $indexStore,
                $spaceRealRoot,
                $now,
                $graceSeconds,
            ): array {
                if (is_link($sessionPath) || !_stattic_cleanup_path_confined($sessionPath, $spaceRealRoot)) {
                    return ['status' => 'skipped', 'bytes' => 0, 'warning' => null];
                }
                $read = _stattic_cleanup_read_strict_json_object($sessionPath, STATTIC_RUNTIME_CLEANUP_SESSION_MAX_BYTES);
                if ($read['state'] === 'absent') {
                    return ['status' => 'absent', 'bytes' => 0, 'warning' => null];
                }
                if ($read['state'] !== 'present' || !is_array($read['data'])) {
                    return ['status' => 'skipped', 'bytes' => 0, 'warning' => 'Skipped unreadable publish session ' . $uploadId . '.'];
                }
                $locked = $read['data'];
                if (!_stattic_cleanup_session_eligible_for_delete($locked, $sessionPath, $now, $graceSeconds)) {
                    return ['status' => 'active', 'bytes' => 0, 'warning' => null];
                }

                $deletedBytes = 0;

                // 1. Remove matching pin if present and confined.
                if (!is_link($pinPath) && is_file($pinPath) && _stattic_cleanup_path_confined($pinPath, $spaceRealRoot)) {
                    $pinSize = _stattic_cleanup_file_reclaimable_bytes($pinPath);
                    _stattic_runtime_assert_private_path($pinPath);
                    if (_stattic_cleanup_unlink_exact($pinPath) === 'deleted') {
                        $deletedBytes += $pinSize;
                    }
                }

                // 2. Atomic compare-and-remove of version-index under the index
                //    store's own stripe lock so a newer session's pointer is never dropped.
                $versionId = $locked['version_id'] ?? null;
                if (is_string($versionId) && _stattic_runtime_id_valid($versionId)) {
                    $indexPath = _stattic_record_store_path($indexStore, $versionId);
                    $removedIndexBytes = _stattic_record_store_mutate(
                        $indexStore,
                        $versionId,
                        static function (?array $_ptr) use ($indexPath, $uploadId, $spaceRealRoot): int {
                            if (is_link($indexPath) || !is_file($indexPath) || !_stattic_cleanup_path_confined($indexPath, $spaceRealRoot)) {
                                return 0;
                            }
                            $ptrRead = _stattic_cleanup_read_strict_json_object($indexPath, 16384);
                            if ($ptrRead['state'] !== 'present' || ($ptrRead['data']['upload_id'] ?? null) !== $uploadId) {
                                return 0;
                            }
                            $idxSize = _stattic_cleanup_file_reclaimable_bytes($indexPath);
                            _stattic_runtime_assert_private_path($indexPath);
                            return _stattic_cleanup_unlink_exact($indexPath) === 'deleted' ? $idxSize : 0;
                        },
                    );
                    if (is_int($removedIndexBytes)) {
                        $deletedBytes += $removedIndexBytes;
                    }
                }

                // 3. Remove session file and verify unlink succeeded.
                $sessionSize = _stattic_cleanup_file_reclaimable_bytes($sessionPath);
                _stattic_runtime_assert_private_path($sessionPath);
                $sessionUnlink = _stattic_cleanup_unlink_exact($sessionPath);
                if ($sessionUnlink === 'absent') {
                    return [
                        'status' => 'absent',
                        'bytes' => $deletedBytes,
                        'warning' => null,
                    ];
                }
                if ($sessionUnlink !== 'deleted') {
                    return [
                        'status' => 'failed',
                        'bytes' => $deletedBytes,
                        'warning' => 'Could not remove expired publish session ' . $uploadId . '.',
                    ];
                }
                return ['status' => 'deleted', 'bytes' => $deletedBytes + $sessionSize, 'warning' => null];
            },
        );

        if (!is_array($outcome)) {
            $category['skipped_count'] += 1;
            $warnings[] = 'Skipped expired publish session ' . $uploadId . ' because its lock was busy.';
            continue;
        }
        if (is_string($outcome['warning'] ?? null)) {
            $warnings[] = $outcome['warning'];
        }
        if (($outcome['status'] ?? null) === 'deleted') {
            $category['deleted_count'] += 1;
            $category['bytes'] += (int) ($outcome['bytes'] ?? 0);
        } else {
            $category['skipped_count'] += 1;
            // Account for single-link pin/index bytes already reclaimed even if the
            // session file itself could not be unlinked (without incrementing deleted_count).
            $category['bytes'] += (int) ($outcome['bytes'] ?? 0);
        }
    }

    return $category;
}

/**
 * Stream-scans a non-symlink regular file for all 64-char lowercase hex SHA-256
 * digests without executing PHP files or decoding large catalogs into PHP arrays.
 * Returns false on symlink or read error (fail closed).
 *
 * @param array<string, true> $liveShas
 */
function _stattic_cleanup_stream_scan_shas(string $path, array &$liveShas): bool
{
    if (is_link($path) || !is_file($path)) {
        return false;
    }
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return false;
    }

    $tail = '';
    while (!feof($handle)) {
        $chunk = fread($handle, STATTIC_RUNTIME_CLEANUP_SCAN_CHUNK_BYTES);
        if ($chunk === false) {
            fclose($handle);
            return false;
        }
        if ($chunk === '') {
            break;
        }
        $window = $tail . $chunk;
        if (preg_match_all('/(?<![a-f0-9])[a-f0-9]{64}(?![a-f0-9])/', $window, $matches) > 0) {
            foreach ($matches[0] as $sha) {
                $liveShas[$sha] = true;
            }
        }
        $tail = strlen($window) > STATTIC_RUNTIME_CLEANUP_SCAN_OVERLAP_BYTES
            ? substr($window, -STATTIC_RUNTIME_CLEANUP_SCAN_OVERLAP_BYTES)
            : $window;
    }

    fclose($handle);
    return true;
}

/**
 * Validates that a version's metadata.json is readable, confined, within the
 * catalog memory bound, and a strictly valid JSON object (no prefix shortcut).
 */
function _stattic_cleanup_validate_metadata_json(string $metadataPath, string $versionRealRoot): bool
{
    if (is_link($metadataPath) || !is_file($metadataPath) || !_stattic_cleanup_path_confined($metadataPath, $versionRealRoot)) {
        return false;
    }
    $size = _stattic_runtime_path_size($metadataPath);
    if ($size === null || $size > STATTIC_RUNTIME_VERSION_CATALOG_MAX_BYTES) {
        return false;
    }
    $raw = _sf_read_racing($metadataPath);
    if (!is_string($raw)) {
        return false;
    }
    $trimmed = ltrim($raw);
    if ($trimmed === '' || $trimmed[0] !== '{') {
        return false;
    }
    if (function_exists('json_validate')) {
        return json_validate($raw);
    }
    $decoded = json_decode($raw, true);
    return json_last_error() === JSON_ERROR_NONE && is_array($decoded);
}

/**
 * Scans a single version directory recursively for 64-hex digests across all
 * `.php` and `.json` files, failing closed on symlinks, corrupt metadata.json,
 * unreadable subdirectories, or unreadable files.
 *
 * Also records a per-version manifest (`scanned_at`, directory `(ino, mtime, ctime,
 * children)`, and file `(ino, size, mtime, ctime)`) so Phase 2 can verify clean
 * old versions using `lstat` alone with ZERO file reads while catching any
 * same-second or in-place mutation.
 *
 * @param array<string, true> $liveShas
 * @param ?array{
 *   scanned_at: int,
 *   shas: array<string, true>,
 *   dirs: array<string, array{ino: int, mtime: int, ctime: int, children: list<string>}>,
 *   files: array<string, array{ino: int, size: int, mtime: int, ctime: int}>
 * } $manifestOut
 * @return array{ok: true}|array{ok: false, reason: string, warning: string}
 */
function _stattic_cleanup_scan_version_dir(
    string $versionDir,
    string $versionsRealRoot,
    array &$liveShas,
    ?array &$manifestOut = null,
): array {
    $scannedAt = time();
    $versionShas = [];
    $dirsManifest = [];
    $filesManifest = [];

    $versionName = basename($versionDir);
    if (is_link($versionDir) || !is_dir($versionDir) || !_stattic_cleanup_path_confined($versionDir, $versionsRealRoot)) {
        return [
            'ok' => false,
            'reason' => 'version_tree_invalid',
            'warning' => 'Aborted unreferenced blob cleanup: version directory ' . $versionName . ' is symlinked or outside Space storage.',
        ];
    }
    $versionRealRoot = realpath($versionDir);
    if (!is_string($versionRealRoot)) {
        return [
            'ok' => false,
            'reason' => 'version_tree_unreadable',
            'warning' => 'Aborted unreferenced blob cleanup: could not resolve version directory ' . $versionName . '.',
        ];
    }
    $versionRealRoot = rtrim(str_replace('\\', '/', $versionRealRoot), '/');

    $metadataPath = $versionDir . '/metadata.json';
    clearstatcache(true, $metadataPath);
    if (file_exists($metadataPath) || is_link($metadataPath)) {
        if (!_stattic_cleanup_validate_metadata_json($metadataPath, $versionRealRoot)) {
            return [
                'ok' => false,
                'reason' => 'version_metadata_unreadable',
                'warning' => 'Aborted unreferenced blob cleanup: metadata.json is unreadable or corrupt in ' . $versionName . '.',
            ];
        }
    } elseif (_stattic_runtime_version_finalized($versionDir)) {
        return [
            'ok' => false,
            'reason' => 'version_metadata_missing',
            'warning' => 'Aborted unreferenced blob cleanup: finalized version ' . $versionName . ' is missing metadata.json.',
        ];
    }

    $stack = [$versionDir];
    while ($stack !== []) {
        $dir = array_pop($stack);
        if (is_link($dir) || !_stattic_cleanup_path_confined($dir, $versionRealRoot, true)) {
            return [
                'ok' => false,
                'reason' => 'version_tree_invalid',
                'warning' => 'Aborted unreferenced blob cleanup: symlinked directory inside ' . $versionName . '.',
            ];
        }
        clearstatcache(true, $dir);
        $dirStat = @lstat($dir);
        if (!is_array($dirStat)) {
            return [
                'ok' => false,
                'reason' => 'version_tree_unreadable',
                'warning' => 'Aborted unreferenced blob cleanup: could not stat version directory ' . $versionName . '.',
            ];
        }
        $children = _stattic_runtime_directory_entries($dir);
        if ($children === null) {
            return [
                'ok' => false,
                'reason' => 'version_tree_unreadable',
                'warning' => 'Aborted unreferenced blob cleanup: could not enumerate version directory ' . $versionName . '.',
            ];
        }
        sort($children);
        $dirsManifest[$dir] = [
            'ino' => (int) ($dirStat['ino'] ?? 0),
            'mtime' => (int) ($dirStat['mtime'] ?? 0),
            'ctime' => (int) ($dirStat['ctime'] ?? 0),
            'children' => $children,
        ];

        foreach ($children as $child) {
            if (is_link($child)) {
                return [
                    'ok' => false,
                    'reason' => 'version_tree_invalid',
                    'warning' => 'Aborted unreferenced blob cleanup: unexpected symlink inside version ' . $versionName . '.',
                ];
            }
            if (is_dir($child)) {
                $stack[] = $child;
                continue;
            }
            if (!is_file($child)) {
                continue;
            }
            if (!str_ends_with($child, '.php') && !str_ends_with($child, '.json')) {
                continue;
            }
            clearstatcache(true, $child);
            $fileStat = @lstat($child);
            if (!is_array($fileStat)) {
                return [
                    'ok' => false,
                    'reason' => 'version_artifact_unreadable',
                    'warning' => 'Aborted unreferenced blob cleanup: could not stat artifact in ' . $versionName . '.',
                ];
            }
            $filesManifest[$child] = [
                'ino' => (int) ($fileStat['ino'] ?? 0),
                'size' => (int) ($fileStat['size'] ?? 0),
                'mtime' => (int) ($fileStat['mtime'] ?? 0),
                'ctime' => (int) ($fileStat['ctime'] ?? 0),
            ];
            if (!_stattic_cleanup_stream_scan_shas($child, $versionShas)) {
                return [
                    'ok' => false,
                    'reason' => 'version_artifact_unreadable',
                    'warning' => 'Aborted unreferenced blob cleanup: could not read artifact in ' . $versionName . '.',
                ];
            }
        }
    }

    foreach ($versionShas as $sha => $_) {
        $liveShas[$sha] = true;
    }
    $manifestOut = [
        'scanned_at' => $scannedAt,
        'shas' => $versionShas,
        'dirs' => $dirsManifest,
        'files' => $filesManifest,
    ];

    return ['ok' => true];
}

/**
 * Checks via metadata-only `lstat` + directory listing (ZERO file reads) whether
 * a previously scanned version directory is provably unchanged since before its
 * `scanned_at` second. Any mismatch in `(ino, size, mtime, ctime)`, changed
 * child list, or timestamp `>= scanned_at` marks the version dirty so Phase 2
 * re-reads it (catching same-second same-length in-place edits).
 *
 * @param array{
 *   scanned_at: int,
 *   shas: array<string, true>,
 *   dirs: array<string, array{ino: int, mtime: int, ctime: int, children: list<string>}>,
 *   files: array<string, array{ino: int, size: int, mtime: int, ctime: int}>
 * } $manifest
 */
function _stattic_cleanup_version_dir_is_clean(array $manifest): bool
{
    $scannedAt = $manifest['scanned_at'];
    if ($scannedAt <= 0 || $manifest['dirs'] === []) {
        return false;
    }

    foreach ($manifest['dirs'] as $dirPath => $expected) {
        clearstatcache(true, $dirPath);
        if (is_link($dirPath) || !is_dir($dirPath)) {
            return false;
        }
        $stat = @lstat($dirPath);
        if (!is_array($stat)) {
            return false;
        }
        $ino = (int) ($stat['ino'] ?? -1);
        $mtime = (int) ($stat['mtime'] ?? 0);
        $ctime = (int) ($stat['ctime'] ?? 0);
        if (
            $ino !== $expected['ino']
            || $mtime !== $expected['mtime']
            || $ctime !== $expected['ctime']
            || $mtime >= $scannedAt
            || $ctime >= $scannedAt
        ) {
            return false;
        }
        $children = _stattic_runtime_directory_entries($dirPath);
        if ($children === null) {
            return false;
        }
        sort($children);
        if ($children !== $expected['children']) {
            return false;
        }
    }

    foreach ($manifest['files'] as $filePath => $expected) {
        clearstatcache(true, $filePath);
        if (is_link($filePath) || !is_file($filePath)) {
            return false;
        }
        $stat = @lstat($filePath);
        if (!is_array($stat)) {
            return false;
        }
        $ino = (int) ($stat['ino'] ?? -1);
        $size = (int) ($stat['size'] ?? -1);
        $mtime = (int) ($stat['mtime'] ?? 0);
        $ctime = (int) ($stat['ctime'] ?? 0);
        if (
            $ino !== $expected['ino']
            || $size !== $expected['size']
            || $mtime !== $expected['mtime']
            || $ctime !== $expected['ctime']
            || $mtime >= $scannedAt
            || $ctime >= $scannedAt
        ) {
            return false;
        }
    }

    return true;
}

/**
 * Refreshes manifests unlocked for only the version directories marked dirty
 * between Phase 1 and Phase 2.
 *
 * @param list<string> $dirtyDirs
 * @param array<string, array> $manifestsByDir
 * @return array{ok: true}|array{ok: false, reason: string, warning: string}
 */
function _stattic_cleanup_refresh_dirty_version_manifests(
    array $dirtyDirs,
    string $versionsRealRoot,
    array &$manifestsByDir,
): array {
    $scratchShas = [];
    foreach ($dirtyDirs as $dir) {
        clearstatcache(true, $dir);
        if (!file_exists($dir) && !is_link($dir) && _sf_path_verifiably_absent($dir)) {
            unset($manifestsByDir[$dir]);
            continue;
        }
        $manifest = null;
        $scan = _stattic_cleanup_scan_version_dir($dir, $versionsRealRoot, $scratchShas, $manifest);
        if ($scan['ok'] !== true) {
            return $scan;
        }
        if (is_array($manifest)) {
            $manifestsByDir[$dir] = $manifest;
        }
    }
    return ['ok' => true];
}

/**
 * Root 1: Enumerates and scans `spaces/<spaceId>/versions/` plus any protected
 * `.rust-previous` dirs. Fails closed on symlinked entries, unexpected regular
 * files, or unknown dot directories.
 *
 * @param list<string> $protectedDotVersionDirs
 * @param array<string, true> $liveShas
 * @param ?array<string, array> $manifestsOut
 * @return array{ok: true}|array{ok: false, reason: string, warning: string}
 */
function _stattic_cleanup_collect_version_roots(
    string $spaceRoot,
    string $spaceRealRoot,
    array $protectedDotVersionDirs,
    array &$liveShas,
    ?array &$manifestsOut = null,
): array {
    $versionsRoot = $spaceRoot . '/versions';
    clearstatcache(true, $versionsRoot);
    if (is_link($versionsRoot)) {
        return [
            'ok' => false,
            'reason' => 'versions_symlinked',
            'warning' => 'Aborted unreferenced blob cleanup: versions directory is a symlink.',
        ];
    }
    $entries = _stattic_runtime_directory_entries($versionsRoot);
    if ($entries === null) {
        return [
            'ok' => false,
            'reason' => 'versions_unreadable',
            'warning' => 'Aborted unreferenced blob cleanup: versions directory could not be enumerated.',
        ];
    }
    if ($entries === []) {
        return ['ok' => true];
    }
    $versionsRealRoot = realpath($versionsRoot);
    if (!is_string($versionsRealRoot)) {
        return [
            'ok' => false,
            'reason' => 'versions_unreadable',
            'warning' => 'Aborted unreferenced blob cleanup: versions directory could not be resolved.',
        ];
    }
    $versionsRealRoot = rtrim(str_replace('\\', '/', $versionsRealRoot), '/');
    if (!_stattic_runtime_path_is_inside($versionsRealRoot, $spaceRealRoot)) {
        return [
            'ok' => false,
            'reason' => 'versions_escape',
            'warning' => 'Aborted unreferenced blob cleanup: versions directory escaped Space storage.',
        ];
    }

    $protectedSet = array_fill_keys($protectedDotVersionDirs, true);

    foreach ($entries as $entry) {
        $base = basename($entry);
        if (is_link($entry)) {
            return [
                'ok' => false,
                'reason' => 'versions_unexpected_entry',
                'warning' => 'Aborted unreferenced blob cleanup: symlinked entry ' . $base . ' in versions directory.',
            ];
        }
        if (!is_dir($entry)) {
            return [
                'ok' => false,
                'reason' => 'versions_unexpected_entry',
                'warning' => 'Aborted unreferenced blob cleanup: unexpected non-directory entry ' . $base . ' in versions directory.',
            ];
        }
        if (str_starts_with($base, '.')) {
            $classified = _stattic_cleanup_classify_interrupted_dir($base);
            if ($classified === null) {
                return [
                    'ok' => false,
                    'reason' => 'versions_unknown_dot_dir',
                    'warning' => 'Aborted unreferenced blob cleanup: unrecognized dot directory ' . $base . ' in versions directory.',
                ];
            }
            if (isset($protectedSet[$entry])) {
                $manifest = null;
                $scan = _stattic_cleanup_scan_version_dir($entry, $versionsRealRoot, $liveShas, $manifest);
                if ($scan['ok'] !== true) {
                    return $scan;
                }
                if ($manifestsOut !== null && is_array($manifest)) {
                    $manifestsOut[$entry] = $manifest;
                }
            }
            continue;
        }

        $manifest = null;
        $scan = _stattic_cleanup_scan_version_dir($entry, $versionsRealRoot, $liveShas, $manifest);
        if ($scan['ok'] !== true) {
            return $scan;
        }
        if ($manifestsOut !== null && is_array($manifest)) {
            $manifestsOut[$entry] = $manifest;
        }
    }

    return ['ok' => true];
}

/**
 * Validates and scans a JSON record-store directory strictly (Roots 2–5).
 * Fails closed on symlinked dir, unexpected subdirs/symlinks/non-JSON non-lock
 * files, unreadable records, corrupt JSON, or literal JSON `null`.
 *
 * @param callable(array, string): void $extractShas
 * @return array{ok: true}|array{ok: false, reason: string, warning: string}
 */
function _stattic_cleanup_scan_record_store_root(
    string $dir,
    string $spaceRealRoot,
    string $rootName,
    string $reasonPrefix,
    callable $extractShas,
    ?int $maxRecordBytes = null,
): array {
    clearstatcache(true, $dir);
    if (is_link($dir)) {
        return [
            'ok' => false,
            'reason' => $reasonPrefix . '_symlinked',
            'warning' => 'Aborted unreferenced blob cleanup: ' . $rootName . ' directory is a symlink.',
        ];
    }
    $entries = _stattic_runtime_directory_entries($dir);
    if ($entries === null) {
        return [
            'ok' => false,
            'reason' => $reasonPrefix . '_unreadable',
            'warning' => 'Aborted unreferenced blob cleanup: ' . $rootName . ' directory could not be enumerated.',
        ];
    }
    if ($entries === []) {
        return ['ok' => true];
    }
    $realDir = realpath($dir);
    if (!is_string($realDir) || !_stattic_runtime_path_is_inside(rtrim(str_replace('\\', '/', $realDir), '/'), $spaceRealRoot)) {
        return [
            'ok' => false,
            'reason' => $reasonPrefix . '_escape',
            'warning' => 'Aborted unreferenced blob cleanup: ' . $rootName . ' directory escaped Space storage.',
        ];
    }
    $realDir = rtrim(str_replace('\\', '/', $realDir), '/');

    foreach ($entries as $entry) {
        $base = basename($entry);
        if (is_link($entry)) {
            return [
                'ok' => false,
                'reason' => $reasonPrefix . '_unexpected_entry',
                'warning' => 'Aborted unreferenced blob cleanup: symlinked entry ' . $base . ' in ' . $rootName . '.',
            ];
        }
        if (is_dir($entry)) {
            return [
                'ok' => false,
                'reason' => $reasonPrefix . '_unexpected_entry',
                'warning' => 'Aborted unreferenced blob cleanup: unexpected subdirectory ' . $base . ' in ' . $rootName . '.',
            ];
        }
        if (str_ends_with($base, '.lock')) {
            continue;
        }
        if (!str_ends_with($base, '.json') || !is_file($entry) || !_stattic_cleanup_path_confined($entry, $realDir)) {
            return [
                'ok' => false,
                'reason' => $reasonPrefix . '_unexpected_entry',
                'warning' => 'Aborted unreferenced blob cleanup: unexpected entry ' . $base . ' in ' . $rootName . '.',
            ];
        }
        $read = _stattic_cleanup_read_strict_json_object($entry, $maxRecordBytes);
        if ($read['state'] === 'absent') {
            continue;
        }
        if ($read['state'] !== 'present' || !is_array($read['data'])) {
            return [
                'ok' => false,
                'reason' => $reasonPrefix . '_record_unreadable',
                'warning' => 'Aborted unreferenced blob cleanup: ' . $rootName . ' record ' . $base . ' is unreadable or corrupt.',
            ];
        }
        $extractShas($read['data'], $entry);
    }

    return ['ok' => true];
}

/**
 * Root 6: Space overlay pointer (`space.json`) and `overlays/overlay-*.php`
 * (which hold `body_sha256` references for SDK tag bodies > 32 KB).
 * Fails closed on any missing/corrupt `space.json`, missing/truncated/corrupt
 * active or sibling overlay, overlays present without `space.json`, symlink,
 * unexpected entry, or unreadable overlay file.
 *
 * @param array<string, true> $liveShas
 * @return array{ok: true}|array{ok: false, reason: string, warning: string}
 */
function _stattic_cleanup_collect_overlay_root(
    string $spaceRoot,
    string $spaceRealRoot,
    array &$liveShas,
): array {
    $overlayFilenamePattern = '/^overlay-([0-9a-f]{' . STATTIC_RUNTIME_ARTIFACT_HASH_PREFIX_LEN . '})\.php$/';
    $spaceJsonPath = $spaceRoot . '/space.json';
    $hasSpaceJson = false;
    clearstatcache(true, $spaceJsonPath);
    if (is_link($spaceJsonPath)) {
        return [
            'ok' => false,
            'reason' => 'space_pointer_symlinked',
            'warning' => 'Aborted unreferenced blob cleanup: space.json is a symlink.',
        ];
    }
    if (file_exists($spaceJsonPath)) {
        $hasSpaceJson = true;
        if (!_stattic_cleanup_path_confined($spaceJsonPath, $spaceRealRoot)) {
            return [
                'ok' => false,
                'reason' => 'space_pointer_escape',
                'warning' => 'Aborted unreferenced blob cleanup: space.json escaped Space storage.',
            ];
        }
        $pointerRead = _stattic_cleanup_read_strict_json_object($spaceJsonPath, 65536);
        if ($pointerRead['state'] !== 'present' || !is_array($pointerRead['data'])) {
            return [
                'ok' => false,
                'reason' => 'space_pointer_unreadable',
                'warning' => 'Aborted unreferenced blob cleanup: space.json is unreadable or corrupt.',
            ];
        }
        $overlayRel = $pointerRead['data']['overlay'] ?? null;
        if (!is_string($overlayRel) || preg_match('~^overlays/overlay-[0-9a-f]{' . STATTIC_RUNTIME_ARTIFACT_HASH_PREFIX_LEN . '}\.php$~D', $overlayRel) !== 1) {
            return [
                'ok' => false,
                'reason' => 'space_pointer_invalid',
                'warning' => 'Aborted unreferenced blob cleanup: space.json overlay pointer is invalid.',
            ];
        }
        $activeOverlayPath = $spaceRoot . '/' . $overlayRel;
        if (
            !_stattic_cleanup_verify_php_artifact($activeOverlayPath, $spaceRealRoot, $overlayFilenamePattern)
            || !_stattic_cleanup_stream_scan_shas($activeOverlayPath, $liveShas)
        ) {
            return [
                'ok' => false,
                'reason' => 'space_overlay_corrupt',
                'warning' => 'Aborted unreferenced blob cleanup: active overlay ' . $overlayRel . ' is missing, truncated, or failed integrity verification.',
            ];
        }
    } elseif (!_sf_path_verifiably_absent($spaceJsonPath)) {
        return [
            'ok' => false,
            'reason' => 'space_pointer_unreadable',
            'warning' => 'Aborted unreferenced blob cleanup: could not verify space.json status.',
        ];
    }

    $overlaysDir = $spaceRoot . '/overlays';
    clearstatcache(true, $overlaysDir);
    if (is_link($overlaysDir)) {
        return [
            'ok' => false,
            'reason' => 'overlays_symlinked',
            'warning' => 'Aborted unreferenced blob cleanup: overlays directory is a symlink.',
        ];
    }
    $entries = _stattic_runtime_directory_entries($overlaysDir);
    if ($entries === null) {
        return [
            'ok' => false,
            'reason' => 'overlays_unreadable',
            'warning' => 'Aborted unreferenced blob cleanup: overlays directory could not be enumerated.',
        ];
    }
    if ($entries === []) {
        return ['ok' => true];
    }
    if (!$hasSpaceJson) {
        return [
            'ok' => false,
            'reason' => 'space_pointer_missing',
            'warning' => 'Aborted unreferenced blob cleanup: space.json is missing while overlay files exist.',
        ];
    }
    $realOverlaysDir = realpath($overlaysDir);
    if (!is_string($realOverlaysDir) || !_stattic_runtime_path_is_inside(rtrim(str_replace('\\', '/', $realOverlaysDir), '/'), $spaceRealRoot)) {
        return [
            'ok' => false,
            'reason' => 'overlays_escape',
            'warning' => 'Aborted unreferenced blob cleanup: overlays directory escaped Space storage.',
        ];
    }
    $realOverlaysDir = rtrim(str_replace('\\', '/', $realOverlaysDir), '/');

    foreach ($entries as $entry) {
        $base = basename($entry);
        if (is_link($entry) || is_dir($entry)) {
            return [
                'ok' => false,
                'reason' => 'overlays_unexpected_entry',
                'warning' => 'Aborted unreferenced blob cleanup: unexpected entry ' . $base . ' in overlays directory.',
            ];
        }
        if (str_ends_with($base, '.lock')) {
            continue;
        }
        if (preg_match($overlayFilenamePattern, $base) !== 1 || !is_file($entry) || !_stattic_cleanup_path_confined($entry, $realOverlaysDir)) {
            return [
                'ok' => false,
                'reason' => 'overlays_unexpected_entry',
                'warning' => 'Aborted unreferenced blob cleanup: unexpected file ' . $base . ' in overlays directory.',
            ];
        }
        if (
            !_stattic_cleanup_verify_php_artifact($entry, $realOverlaysDir, $overlayFilenamePattern)
            || !_stattic_cleanup_stream_scan_shas($entry, $liveShas)
        ) {
            return [
                'ok' => false,
                'reason' => 'space_overlay_corrupt',
                'warning' => 'Aborted unreferenced blob cleanup: overlay ' . $base . ' is truncated or failed integrity verification.',
            ];
        }
    }

    return ['ok' => true];
}

/**
 * Collects live referenced SHA-256 digests from the 5 dynamic Space roots
 * (uploads, commerce-assets, pins, publish-sessions, overlays).
 *
 * @param array<string, true> $liveShas
 * @return array{ok: true}|array{ok: false, reason: string, warning: string}
 */
function _stattic_cleanup_collect_dynamic_roots(
    string $spaceRoot,
    string $spaceRealRoot,
    int $now,
    int $graceSeconds,
    array &$liveShas,
): array {
    $retentionFloor = max($graceSeconds, STATTIC_RUNTIME_CLEANUP_SESSION_MIN_RETENTION_SECONDS);
    $pinExpiryCutoff = $now - $retentionFloor;

    // Root 2: spaces/<spaceId>/uploads/objects/*.json
    $uploadsCheck = _stattic_cleanup_scan_record_store_root(
        $spaceRoot . '/uploads/objects',
        $spaceRealRoot,
        'uploads/objects',
        'uploads',
        static function (array $decoded) use (&$liveShas): void {
            $sha = is_string($decoded['sha256'] ?? null) ? strtolower(trim($decoded['sha256'])) : '';
            if (_stattic_is_sha256_hex($sha)) {
                $liveShas[$sha] = true;
            }
        },
    );
    if ($uploadsCheck['ok'] !== true) {
        return $uploadsCheck;
    }

    // Root 3: spaces/<spaceId>/commerce-assets/*.json
    $commerceCheck = _stattic_cleanup_scan_record_store_root(
        $spaceRoot . '/commerce-assets',
        $spaceRealRoot,
        'commerce-assets',
        'commerce_assets',
        static function (array $decoded) use (&$liveShas): void {
            $object = is_array($decoded['object'] ?? null) ? $decoded['object'] : null;
            $objectSha = is_array($object) && is_string($object['sha256'] ?? null)
                ? strtolower(trim($object['sha256']))
                : '';
            if (_stattic_is_sha256_hex($objectSha)) {
                $liveShas[$objectSha] = true;
            }
            $topSha = is_string($decoded['sha256'] ?? null) ? strtolower(trim($decoded['sha256'])) : '';
            if (_stattic_is_sha256_hex($topSha)) {
                $liveShas[$topSha] = true;
            }
        },
    );
    if ($commerceCheck['ok'] !== true) {
        return $commerceCheck;
    }

    // Root 4: Non-expired (or unparseable-expiry / within retention floor) pins
    $pinsCheck = _stattic_cleanup_scan_record_store_root(
        $spaceRoot . '/pins',
        $spaceRealRoot,
        'pins',
        'pins',
        static function (array $decoded) use (&$liveShas, $pinExpiryCutoff): void {
            $expiresAt = _stattic_record_store_timestamp($decoded['expires_at'] ?? null);
            if ($expiresAt !== null && $expiresAt < $pinExpiryCutoff) {
                return;
            }
            if (is_array($decoded['shas'] ?? null)) {
                foreach ($decoded['shas'] as $rawSha) {
                    $sha = is_string($rawSha) ? strtolower(trim($rawSha)) : '';
                    if (_stattic_is_sha256_hex($sha)) {
                        $liveShas[$sha] = true;
                    }
                }
            }
        },
    );
    if ($pinsCheck['ok'] !== true) {
        return $pinsCheck;
    }

    // Root 5: Remaining non-expired / unparseable-expiry / within-retention publish sessions
    $sessionsCheck = _stattic_cleanup_scan_record_store_root(
        $spaceRoot . '/publish-sessions',
        $spaceRealRoot,
        'publish-sessions',
        'publish_sessions',
        static function (array $decoded, string $entryPath) use (&$liveShas, $now, $graceSeconds): void {
            if (_stattic_cleanup_session_eligible_for_delete($decoded, $entryPath, $now, $graceSeconds)) {
                return;
            }
            foreach (_stattic_runtime_publish_session_shas($decoded) as $sha) {
                $liveShas[$sha] = true;
            }
            if (is_array($decoded['accepted'] ?? null)) {
                foreach (array_keys($decoded['accepted']) as $rawSha) {
                    $sha = is_string($rawSha) ? strtolower(trim($rawSha)) : '';
                    if (_stattic_is_sha256_hex($sha)) {
                        $liveShas[$sha] = true;
                    }
                }
            }
        },
        STATTIC_RUNTIME_CLEANUP_SESSION_MAX_BYTES,
    );
    if ($sessionsCheck['ok'] !== true) {
        return $sessionsCheck;
    }

    // Root 6: Space overlays (space.json + overlays/overlay-*.php)
    return _stattic_cleanup_collect_overlay_root($spaceRoot, $spaceRealRoot, $liveShas);
}

/**
 * Category 5 (Phase 1): Lock-free scan of all 6 reference roots and CAS shards.
 *
 * @param list<string> $protectedDotVersionDirs
 * @param list<string> $warnings
 * @return array{
 *   ok: bool,
 *   category: array,
 *   candidates: list<array{sha: string, path: string, size: int}>,
 *   version_manifests: array<string, array>,
 *   blobs_real_root: ?string
 * }
 */
function _stattic_cleanup_scan_unreferenced_blobs(
    string $privateRoot,
    string $spaceId,
    string $spaceRealRoot,
    int $now,
    int $graceSeconds,
    array $protectedDotVersionDirs,
    array &$warnings,
): array {
    $spaceRoot = _stattic_space_root($privateRoot, $spaceId);
    $liveShas = [];
    $versionManifests = [];

    $versionsCheck = _stattic_cleanup_collect_version_roots(
        $spaceRoot,
        $spaceRealRoot,
        $protectedDotVersionDirs,
        $liveShas,
        $versionManifests,
    );
    if ($versionsCheck['ok'] !== true) {
        $warnings[] = $versionsCheck['warning'];
        return [
            'ok' => false,
            'category' => _stattic_cleanup_empty_category($versionsCheck['reason']),
            'candidates' => [],
            'version_manifests' => [],
            'blobs_real_root' => null,
        ];
    }

    $dynamicCheck = _stattic_cleanup_collect_dynamic_roots(
        $spaceRoot,
        $spaceRealRoot,
        $now,
        $graceSeconds,
        $liveShas,
    );
    if ($dynamicCheck['ok'] !== true) {
        $warnings[] = $dynamicCheck['warning'];
        return [
            'ok' => false,
            'category' => _stattic_cleanup_empty_category($dynamicCheck['reason']),
            'candidates' => [],
            'version_manifests' => [],
            'blobs_real_root' => null,
        ];
    }

    $blobsRoot = $spaceRoot . '/blobs';
    clearstatcache(true, $blobsRoot);
    if (is_link($blobsRoot)) {
        $warnings[] = 'Aborted unreferenced blob cleanup: blobs directory is a symlink.';
        return [
            'ok' => false,
            'category' => _stattic_cleanup_empty_category('blobs_symlinked'),
            'candidates' => [],
            'version_manifests' => [],
            'blobs_real_root' => null,
        ];
    }
    $shardDirs = _stattic_runtime_directory_entries($blobsRoot);
    if ($shardDirs === null) {
        $warnings[] = 'Aborted unreferenced blob cleanup: blobs directory could not be enumerated.';
        return [
            'ok' => false,
            'category' => _stattic_cleanup_empty_category('blobs_unreadable'),
            'candidates' => [],
            'version_manifests' => [],
            'blobs_real_root' => null,
        ];
    }
    if ($shardDirs === []) {
        return [
            'ok' => true,
            'category' => _stattic_cleanup_empty_category(),
            'candidates' => [],
            'version_manifests' => $versionManifests,
            'blobs_real_root' => null,
        ];
    }

    $blobsRealRoot = realpath($blobsRoot);
    if (!is_string($blobsRealRoot) || !_stattic_runtime_path_is_inside(rtrim(str_replace('\\', '/', $blobsRealRoot), '/'), $spaceRealRoot)) {
        $warnings[] = 'Aborted unreferenced blob cleanup: blobs directory escaped Space storage.';
        return [
            'ok' => false,
            'category' => _stattic_cleanup_empty_category('blobs_escape'),
            'candidates' => [],
            'version_manifests' => [],
            'blobs_real_root' => null,
        ];
    }
    $blobsRealRoot = rtrim(str_replace('\\', '/', $blobsRealRoot), '/');

    $blobEntries = [];
    foreach ($shardDirs as $shardDir) {
        $shardName = basename($shardDir);
        if (preg_match('/^[a-f0-9]{2}$/', $shardName) !== 1 || is_link($shardDir) || !is_dir($shardDir)) {
            continue;
        }
        $entries = _stattic_runtime_directory_entries($shardDir);
        if ($entries === null) {
            $warnings[] = 'Aborted unreferenced blob cleanup: blob shard ' . $shardName . ' could not be enumerated.';
            return [
                'ok' => false,
                'category' => _stattic_cleanup_empty_category('blob_shard_unreadable'),
                'candidates' => [],
                'version_manifests' => [],
                'blobs_real_root' => null,
            ];
        }
        foreach ($entries as $blobPath) {
            $sha = basename($blobPath);
            if (str_starts_with($sha, '.') || !_stattic_is_sha256_hex($sha) || !str_starts_with($sha, $shardName)) {
                continue;
            }
            $blobEntries[] = [$sha, $blobPath];
        }
    }

    $category = _stattic_cleanup_empty_category();
    $ctimeCutoff = $now - $graceSeconds;
    $candidates = [];

    foreach ($blobEntries as [$sha, $blobPath]) {
        $category['scanned_count'] += 1;
        if (isset($liveShas[$sha])) {
            continue;
        }

        clearstatcache(true, $blobPath);
        $stat = @lstat($blobPath);
        if (!is_array($stat) || is_link($blobPath) || !is_file($blobPath) || !_stattic_cleanup_path_confined($blobPath, $blobsRealRoot)) {
            $category['skipped_count'] += 1;
            continue;
        }
        if ((int) ($stat['nlink'] ?? 0) !== 1) {
            $category['skipped_count'] += 1;
            continue;
        }
        // NEVER use filemtime() on CAS blobs (content-derived past mtimes).
        // Use inode ctime so freshly committed or deduplicated blobs stay protected.
        $ctime = (int) ($stat['ctime'] ?? 0);
        if ($ctime <= 0 || $ctime > $ctimeCutoff) {
            $category['skipped_count'] += 1;
            continue;
        }

        $size = (int) ($stat['size'] ?? 0);
        $category['matched_count'] += 1;
        $category['bytes'] += $size;
        $candidates[] = ['sha' => $sha, 'path' => $blobPath, 'size' => $size];
    }

    return [
        'ok' => true,
        'category' => $category,
        'candidates' => $candidates,
        'version_manifests' => $versionManifests,
        'blobs_real_root' => $blobsRealRoot,
    ];
}

/**
 * Category 5 (Phase 2 single locked attempt): Runs under `space write lock` +
 * `CAS-GC LOCK_EX`.
 *
 * Clean old versions (every scanned dir and file matches Phase 1 `(ino, size,
 * mtime, ctime)` and has `mtime < scanned_at && ctime < scanned_at`) reuse their
 * Phase 1 live SHAs with ZERO file reads under lock. Any new or dirty version
 * (including same-second same-length in-place edits) is re-read directly if the
 * dirty set is small (`<= 8` dirs), or returned as `'retry'` so the caller
 * releases locks, re-scans only dirty dirs unlocked, and retries cleanly.
 *
 * @param list<string> $phase2ProtectedDotDirs
 * @param list<string> $warnings
 * @return array{status: 'done', category: array}|array{status: 'retry', dirty_dirs: list<string>, versions_real_root: string}
 */
function _stattic_cleanup_execute_unreferenced_blobs_attempt(
    string $privateRoot,
    string $spaceId,
    string $spaceRealRoot,
    array $plan,
    array $phase2ProtectedDotDirs,
    int $now,
    int $graceSeconds,
    array &$warnings,
): array {
    if ($plan['ok'] !== true) {
        return ['status' => 'done', 'category' => $plan['category']];
    }
    $category = $plan['category'];
    $category['deleted_count'] = 0;
    $category['bytes'] = 0;

    if ($plan['candidates'] === [] || $plan['blobs_real_root'] === null) {
        return ['status' => 'done', 'category' => $category];
    }

    $spaceRoot = _stattic_space_root($privateRoot, $spaceId);
    $versionsRoot = $spaceRoot . '/versions';
    $liveShas = [];
    $versionManifests = is_array($plan['version_manifests'] ?? null) ? $plan['version_manifests'] : [];
    $protectedSet = array_fill_keys($phase2ProtectedDotDirs, true);

    clearstatcache(true, $versionsRoot);
    if (is_link($versionsRoot)) {
        $warnings[] = 'Aborted unreferenced blob cleanup: versions directory is a symlink.';
        $category['skipped_reason'] = 'versions_symlinked';
        $category['skipped_count'] += count($plan['candidates']);
        return ['status' => 'done', 'category' => $category];
    }
    $entries = _stattic_runtime_directory_entries($versionsRoot);
    if ($entries === null) {
        $warnings[] = 'Aborted unreferenced blob cleanup: versions directory could not be enumerated.';
        $category['skipped_reason'] = 'versions_unreadable';
        $category['skipped_count'] += count($plan['candidates']);
        return ['status' => 'done', 'category' => $category];
    }

    if ($entries !== []) {
        $versionsRealRoot = realpath($versionsRoot);
        if (!is_string($versionsRealRoot)) {
            $warnings[] = 'Aborted unreferenced blob cleanup: versions directory could not be resolved.';
            $category['skipped_reason'] = 'versions_unreadable';
            $category['skipped_count'] += count($plan['candidates']);
            return ['status' => 'done', 'category' => $category];
        }
        $versionsRealRoot = rtrim(str_replace('\\', '/', $versionsRealRoot), '/');
        if (!_stattic_runtime_path_is_inside($versionsRealRoot, $spaceRealRoot)) {
            $warnings[] = 'Aborted unreferenced blob cleanup: versions directory escaped Space storage.';
            $category['skipped_reason'] = 'versions_escape';
            $category['skipped_count'] += count($plan['candidates']);
            return ['status' => 'done', 'category' => $category];
        }

        $dirtyDirs = [];
        foreach ($entries as $entry) {
            $base = basename($entry);
            if (is_link($entry)) {
                $warnings[] = 'Aborted unreferenced blob cleanup: symlinked entry ' . $base . ' in versions directory.';
                $category['skipped_reason'] = 'versions_unexpected_entry';
                $category['skipped_count'] += count($plan['candidates']);
                return ['status' => 'done', 'category' => $category];
            }
            if (!is_dir($entry)) {
                $warnings[] = 'Aborted unreferenced blob cleanup: unexpected non-directory entry ' . $base . ' in versions directory.';
                $category['skipped_reason'] = 'versions_unexpected_entry';
                $category['skipped_count'] += count($plan['candidates']);
                return ['status' => 'done', 'category' => $category];
            }
            if (str_starts_with($base, '.')) {
                $classified = _stattic_cleanup_classify_interrupted_dir($base);
                if ($classified === null) {
                    $warnings[] = 'Aborted unreferenced blob cleanup: unrecognized dot directory ' . $base . ' in versions directory.';
                    $category['skipped_reason'] = 'versions_unknown_dot_dir';
                    $category['skipped_count'] += count($plan['candidates']);
                    return ['status' => 'done', 'category' => $category];
                }
                // Any `.<versionId>.rust-previous` still present in Phase 2 (whether
                // preserved earlier or created during an unlocked retry window) MUST be
                // treated as a live CAS root; never skip it due to an earlier snapshot.
                if ($classified['kind'] !== 'rust_previous' && !isset($protectedSet[$entry])) {
                    continue;
                }
            }

            if (
                isset($versionManifests[$entry])
                && is_array($versionManifests[$entry])
                && _stattic_cleanup_version_dir_is_clean($versionManifests[$entry])
            ) {
                foreach ($versionManifests[$entry]['shas'] as $sha => $_) {
                    $liveShas[$sha] = true;
                }
            } else {
                $dirtyDirs[] = $entry;
            }
        }

        if (count($dirtyDirs) > STATTIC_RUNTIME_CLEANUP_PHASE2_LOCKED_RESCAN_LIMIT) {
            return [
                'status' => 'retry',
                'dirty_dirs' => $dirtyDirs,
                'versions_real_root' => $versionsRealRoot,
            ];
        }

        foreach ($dirtyDirs as $dirtyDir) {
            $scan = _stattic_cleanup_scan_version_dir($dirtyDir, $versionsRealRoot, $liveShas);
            if ($scan['ok'] !== true) {
                $warnings[] = $scan['warning'];
                $category['skipped_reason'] = $scan['reason'];
                $category['skipped_count'] += count($plan['candidates']);
                return ['status' => 'done', 'category' => $category];
            }
        }
    }

    // Always re-read the lightweight dynamic roots under the exclusive locks.
    $dynamicRecheck = _stattic_cleanup_collect_dynamic_roots(
        $spaceRoot,
        $spaceRealRoot,
        $now,
        $graceSeconds,
        $liveShas,
    );
    if ($dynamicRecheck['ok'] !== true) {
        $warnings[] = $dynamicRecheck['warning'];
        $category['skipped_reason'] = $dynamicRecheck['reason'];
        $category['skipped_count'] += count($plan['candidates']);
        return ['status' => 'done', 'category' => $category];
    }

    $blobsRealRoot = $plan['blobs_real_root'];
    $ctimeCutoff = $now - $graceSeconds;

    foreach ($plan['candidates'] as $candidate) {
        $sha = $candidate['sha'];
        $blobPath = $candidate['path'];
        if (isset($liveShas[$sha])) {
            $category['skipped_count'] += 1;
            continue;
        }
        if (!_stattic_cleanup_path_confined($blobPath, $blobsRealRoot)) {
            $category['skipped_count'] += 1;
            continue;
        }
        clearstatcache(true, $blobPath);
        $stat = @lstat($blobPath);
        if (
            !is_array($stat)
            || is_link($blobPath)
            || !is_file($blobPath)
            || (int) ($stat['nlink'] ?? 0) !== 1
            || (int) ($stat['ctime'] ?? 0) <= 0
            || (int) ($stat['ctime'] ?? 0) > $ctimeCutoff
        ) {
            $category['skipped_count'] += 1;
            continue;
        }

        $size = (int) ($stat['size'] ?? $candidate['size']);
        _stattic_runtime_assert_private_path($blobPath);
        $unlinkOutcome = _stattic_cleanup_unlink_exact($blobPath);
        if ($unlinkOutcome === 'deleted') {
            $category['deleted_count'] += 1;
            $category['bytes'] += $size;
        } elseif ($unlinkOutcome === 'failed') {
            $category['skipped_count'] += 1;
            $warnings[] = 'Could not remove unreferenced blob ' . $sha . '.';
        } else {
            $category['skipped_count'] += 1;
        }
    }

    return ['status' => 'done', 'category' => $category];
}

/**
 * Convenience wrapper around `_stattic_cleanup_execute_unreferenced_blobs_attempt`
 * for callers that already hold the required locks or invoke Phase 2 directly.
 *
 * @param list<string> $phase2ProtectedDotDirs
 * @param list<string> $warnings
 */
function _stattic_cleanup_execute_unreferenced_blobs(
    string $privateRoot,
    string $spaceId,
    string $spaceRealRoot,
    array $plan,
    array $phase2ProtectedDotDirs,
    int $now,
    int $graceSeconds,
    array &$warnings,
): array {
    $attempt = _stattic_cleanup_execute_unreferenced_blobs_attempt(
        $privateRoot,
        $spaceId,
        $spaceRealRoot,
        $plan,
        $phase2ProtectedDotDirs,
        $now,
        $graceSeconds,
        $warnings,
    );
    if ($attempt['status'] === 'done') {
        return $attempt['category'];
    }
    $refresh = _stattic_cleanup_refresh_dirty_version_manifests(
        $attempt['dirty_dirs'],
        $attempt['versions_real_root'],
        $plan['version_manifests'],
    );
    if ($refresh['ok'] !== true) {
        $warnings[] = $refresh['warning'];
        $category = $plan['category'];
        $category['deleted_count'] = 0;
        $category['bytes'] = 0;
        $category['skipped_reason'] = $refresh['reason'];
        $category['skipped_count'] += count($plan['candidates']);
        return $category;
    }
    $second = _stattic_cleanup_execute_unreferenced_blobs_attempt(
        $privateRoot,
        $spaceId,
        $spaceRealRoot,
        $plan,
        $phase2ProtectedDotDirs,
        $now,
        $graceSeconds,
        $warnings,
    );
    if ($second['status'] === 'done') {
        return $second['category'];
    }
    $warnings[] = 'Aborted unreferenced blob cleanup: versions directory changed concurrently during cleanup.';
    $category = $plan['category'];
    $category['deleted_count'] = 0;
    $category['bytes'] = 0;
    $category['skipped_reason'] = 'versions_mutating_concurrently';
    $category['skipped_count'] += count($plan['candidates']);
    return $category;
}
