<?php
declare(strict_types=1);

require_once __DIR__ . '/lock.php';
require_once __DIR__ . '/storage.php';

// THE id-keyed JSON record store: one directory of `{id}.json` records. Do not
// open-code glob/read/write/expire loops over such a directory. Open a store.
//
// `retention` says when sweep() may drop a record:
//   mtime_seconds  expires this long after its mtime
//   field/field_seconds  a record field carrying its own expiry
//   fallback_field/fallback_seconds  used when `field` is absent or unparseable;
//     an unreadable record then expires
//   statuses       only these record statuses ever expire
//   throttle_seconds/marker  sweep cadence
function _stattic_record_store(string $root, array $descriptor = []): array
{
    return $descriptor + [
        'root' => rtrim($root, '/'),
        'retention' => null,
    ];
}

// For lanes whose emptiness is itself an answer: materializes the directory so
// the store is inspectable before it has ever held a record.
function _stattic_record_store_ensure(array $store): void
{
    _stattic_runtime_mkdir($store['root']);
}

function _stattic_record_store_path(array $store, string $id): string
{
    $path = $store['root'] . '/' . $id . '.json';
    _stattic_runtime_assert_private_path($path);
    return $path;
}

/**
 * Fail-closed record-store enumeration. Returns `[]` when the store directory
 * does not exist yet, a sorted list of ids when enumerated cleanly, or `null`
 * if an existing directory could not be read.
 *
 * @return list<string>|null
 */
function _stattic_record_store_ids_strict(array $store): ?array
{
    $entries = _stattic_runtime_directory_entries($store['root']);
    if (!is_array($entries)) {
        return null;
    }
    $ids = [];
    foreach ($entries as $path) {
        if (!is_string($path) || !str_ends_with($path, '.json')) {
            continue;
        }
        $ids[] = basename($path, '.json');
    }
    sort($ids, SORT_STRING);
    return $ids;
}

/** @return list<string> ids in ascending id order. */
function _stattic_record_store_ids(array $store): array
{
    return _stattic_record_store_ids_strict($store) ?? [];
}

/**
 * THE unavailable-aware read: absent is a CONCLUSION, everything else is a
 * read this process could not complete. `_stattic_runtime_read_json` already
 * separates "verifiably not there" (null) from "there and unusable" (false);
 * a stored literal `null` or scalar is likewise a record this process cannot
 * act on. Callers whose correctness depends on "there is provably no record"
 * — admission, terminal-state reads — read through this instead of get().
 *
 * @return array{state:'absent'|'present'|'unavailable', record:?array}
 */
function _stattic_record_store_read(array $store, string $id): array
{
    $path = _stattic_record_store_path($store, $id);
    $decoded = _stattic_runtime_read_json($path);
    if (is_array($decoded)) {
        return ['state' => 'present', 'record' => $decoded];
    }
    if ($decoded === null && !is_file($path)) {
        return ['state' => 'absent', 'record' => null];
    }
    return ['state' => 'unavailable', 'record' => null];
}

// Absence and unavailability collapse here on purpose: callers that only need a
// record when there is one. Anything that must tell them apart reads above.
function _stattic_record_store_get(array $store, string $id): ?array
{
    return _stattic_record_store_read($store, $id)['record'];
}

function _stattic_record_store_put(array $store, string $id, array $record): void
{
    _stattic_runtime_write_json_atomic(_stattic_record_store_path($store, $id), $record, $store['throw_on_failure'] ?? false);
}

// An exclusive create is the only atomic "first writer wins" the filesystem
// offers, so a claim never goes through the tmp+rename primitive. $expiresAt is
// stamped as the mtime, which is what a retention `mtime_seconds` of 0 reads.
// False means unclaimed: already present, OR unwritable. Callers that must tell
// those apart check the on-disk evidence.
function _stattic_record_store_claim(array $store, string $id, array $record, int $expiresAt): bool
{
    $path = _stattic_record_store_path($store, $id);
    $handle = _sf_fopen_exclusive_racing($path);
    if ($handle === false) {
        return false;
    }
    $payload = json_encode($record, JSON_UNESCAPED_SLASHES) . "\n";
    $written = fwrite($handle, $payload);
    fclose($handle);
    // A short write (disk full) leaves an empty marker that reads as a valid
    // claim while recording no exp, so a jti guard would answer "ok" and drop
    // the id forever. Removing the stub sends the caller down its "no marker on
    // disk" retryable path.
    if ($written !== strlen($payload)) {
        unlink($path);
        return false;
    }
    touch($path, $expiresAt);
    return true;
}

function _stattic_record_store_delete(array $store, string $id): void
{
    // Fail closed on an empty id: it would address the store root itself, which
    // the private-path assert cannot catch (the root is inside private storage).
    if ($id === '') {
        return;
    }
    $path = _stattic_record_store_path($store, $id);
    clearstatcache(true, $path);
    if (!file_exists($path) && !is_link($path) && _sf_path_verifiably_absent($path)) {
        return;
    }
    // A concurrent delete can land between the probe above and this unlink.
    _sf_unlink_racing($path);
}

// Mutate-under-lock: the critical section receives the record as it stands
// (null when absent or unreadable) plus the underlying read state
// (`'present'|'absent'|'unavailable'`) as an optional second argument, and
// persists whatever it decides through put/delete on this or any store keyed by
// the same id.
function _stattic_record_store_mutate(array $store, string $id, callable $critical): mixed
{
    if ($store['throw_on_failure'] ?? false) {
        if (!_stattic_runtime_mkdir_soft($store['root'])) throw new RuntimeException('record_store_unavailable');
    } else {
        _stattic_runtime_mkdir($store['root']);
    }
    return _stattic_lock_with(
        _stattic_lock_stripe_path($store['root'], $id),
        STATTIC_LOCK_WAIT,
        ($store['throw_on_failure'] ?? false) ? static fn () => throw new RuntimeException('record_store_unavailable') : null,
        static function () use ($store, $id, $critical): mixed {
            $read = _stattic_record_store_read($store, $id);
            return $critical($read['record'], $read['state']);
        },
    );
}

/**
 * $budgetDeadline is the CALLER's clock, consulted between records: one record
 * is the bounded unit of work, so a tick that runs out mid-store leaves the rest
 * for the next pass. A truncated pass does NOT stamp the cadence marker, because
 * the cadence is meant to say "this store was walked", and a caller tells the
 * two apart by re-reading the clock it handed in.
 */
function _stattic_record_store_sweep(array $store, ?int $now = null, ?float $budgetDeadline = null): int
{
    $retention = $store['retention'];
    if ($retention === null || !is_dir($store['root'])) {
        return 0;
    }
    $now ??= time();
    $throttled = isset($retention['throttle_seconds']);
    if ($throttled && !_stattic_marker_due($retention['marker'], (int) $retention['throttle_seconds'], $now)) {
        return 0;
    }
    // Stamped up front when nothing can cut the walk short: concurrent callers
    // racing a stale marker may both run, and this is what keeps that to one.
    if ($throttled && $budgetDeadline === null) {
        _stattic_marker_stamp($retention['marker'], $now);
    }
    $swept = 0;
    $complete = true;
    foreach (_stattic_record_store_ids($store) as $id) {
        if ($budgetDeadline !== null && microtime(true) >= $budgetDeadline) {
            $complete = false;
            break;
        }
        $expiresAt = _stattic_record_store_expires_at($store, $id, $retention);
        if ($expiresAt !== null && $expiresAt < $now) {
            // Re-verify expiry under the record's stripe lock before deleting so
            // a concurrent writer replacing this record (for example a newly
            // written publish-session-index pointer) cannot lose its fresh value.
            $deleted = _stattic_record_store_mutate(
                $store,
                $id,
                static function (?array $_record) use ($store, $id, $retention, $now): bool {
                    $lockedExpiresAt = _stattic_record_store_expires_at($store, $id, $retention);
                    if ($lockedExpiresAt === null || $lockedExpiresAt >= $now) {
                        return false;
                    }
                    _stattic_record_store_delete($store, $id);
                    return true;
                },
            );
            if ($deleted === true) {
                $swept += 1;
            }
        }
    }
    if ($throttled && $budgetDeadline !== null && $complete) {
        _stattic_marker_stamp($retention['marker'], $now);
    }
    return $swept;
}

// Null means never dropped: a record whose status is out of scope, or one this
// process cannot classify at all.
function _stattic_record_store_expires_at(array $store, string $id, array $retention): ?int
{
    $record = isset($retention['field']) || isset($retention['statuses'])
        ? _stattic_record_store_get($store, $id)
        : null;
    if (isset($retention['statuses']) && !in_array($record['status'] ?? null, $retention['statuses'], true)) {
        return null;
    }
    $expiresAt = null;
    if (isset($retention['mtime_seconds'])) {
        $mtime = filemtime(_stattic_record_store_path($store, $id));
        if ($mtime === false) {
            return null;
        }
        $expiresAt = $mtime + (int) $retention['mtime_seconds'];
    }
    if (!isset($retention['field'])) {
        return $expiresAt;
    }
    $fieldAt = _stattic_record_store_timestamp($record[$retention['field']] ?? null);
    if ($fieldAt !== null) {
        $fieldAt += (int) ($retention['field_seconds'] ?? 0);
    } elseif (isset($retention['fallback_field'])) {
        $fallbackAt = _stattic_record_store_timestamp($record[$retention['fallback_field']] ?? null);
        $fieldAt = $fallbackAt === null ? 0 : $fallbackAt + (int) ($retention['fallback_seconds'] ?? 0);
    }
    if ($fieldAt === null) {
        return $expiresAt;
    }
    return $expiresAt === null ? $fieldAt : max($expiresAt, $fieldAt);
}

function _stattic_record_store_timestamp(mixed $value): ?int
{
    if (is_int($value)) {
        return $value;
    }
    if (!is_string($value) || trim($value) === '') {
        return null;
    }
    if (is_numeric($value)) {
        return (int) $value;
    }
    $parsed = strtotime($value);
    return $parsed === false ? null : $parsed;
}
