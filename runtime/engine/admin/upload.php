<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/admission.php';
require_once __DIR__ . '/../shared/context.php';
require_once __DIR__ . '/../shared/egress.php';
require_once __DIR__ . '/../shared/http.php';
require_once __DIR__ . '/../shared/storage.php';
require_once __DIR__ . '/../shared/record-store.php';
require_once __DIR__ . '/upload-policy.php';
require_once __DIR__ . '/auth.php';

const STATTIC_RUNTIME_UPLOAD_HAVE_MAX_SHAS = 2048;
const STATTIC_RUNTIME_INGEST_CONCURRENCY_PER_SPACE = 4;
const STATTIC_RUNTIME_UPLOAD_SOURCE_URL_TIMEOUT_SECONDS = 30;
const STATTIC_RUNTIME_UPLOAD_SOURCE_URL_CONNECT_TIMEOUT_SECONDS = 5;
const STATTIC_RUNTIME_BULK_CAS_MAX_COMPRESSED_BYTES = 134217728; // 128 MiB
const STATTIC_RUNTIME_BULK_CAS_MAX_EXPANDED_BYTES = 134217728; // 128 MiB
const STATTIC_RUNTIME_BULK_CAS_MAX_BLOBS = 2000;

function _stattic_runtime_publish_pins_store(string $privateRoot, string $spaceId): array
{
    $spaceId = _stattic_runtime_id($spaceId, 'space_id');
    // Every pin carries an `expires_at`; the retention pass drops expired pins.
    return _stattic_record_store(
        _stattic_space_root($privateRoot, $spaceId) . '/pins',
        ['retention' => ['field' => 'expires_at']],
    );
}

function _stattic_runtime_publish_pin_id(string $uploadId): string
{
    return 'publish-' . _stattic_runtime_id($uploadId, 'upload_id');
}

/** @return list<string> */
function _stattic_runtime_publish_session_shas(array $session): array
{
    $shas = [];
    foreach (['manifest', 'retained_files'] as $field) {
        foreach ((is_array($session[$field] ?? null) ? $session[$field] : []) as $entry) {
            $sha = is_array($entry) && is_string($entry['sha256'] ?? null)
                ? strtolower(trim($entry['sha256']))
                : '';
            if (_stattic_is_sha256_hex($sha)) {
                $shas[$sha] = true;
            }
        }
    }
    $result = array_keys($shas);
    sort($result, SORT_STRING);
    return $result;
}

/** @return array<string,int> */
function _stattic_runtime_publish_session_declared_sizes(array $session): array
{
    $sizes = [];
    foreach ((is_array($session['manifest'] ?? null) ? $session['manifest'] : []) as $entry) {
        if (is_array($entry) && is_string($entry['sha256'] ?? null)) {
            $sizes[strtolower($entry['sha256'])] = (int) ($entry['size'] ?? -1);
        }
    }
    return $sizes;
}

// A pin names the bytes a publish session holds, bounded by `expires_at`. This
// writer refuses an unbounded pin.
function _stattic_runtime_publish_session_write_pin(string $privateRoot, string $spaceId, string $uploadId, array $session): void
{
    $expiresAt = _stattic_record_store_timestamp($session['expires_at'] ?? null);
    if ($expiresAt === null) {
        _stattic_problem_response(
            500,
            'upload_session_pin_unbounded',
            'Publish session has no usable expiry, so its blob pin cannot be written.'
        );
    }
    _stattic_record_store_put(
        _stattic_runtime_publish_pins_store($privateRoot, $spaceId),
        _stattic_runtime_publish_pin_id($uploadId),
        [
            'shas' => _stattic_runtime_publish_session_shas($session),
            // Normalized, so the stored form always parses rather than
            // whatever the session carried.
            'expires_at' => gmdate('c', $expiresAt),
        ],
    );
}

function _stattic_runtime_publish_session_create(string $privateRoot, string $spaceId, string $uploadId, array $record): array
{
    $spaceId = _stattic_runtime_id($spaceId, 'space_id');
    $uploadId = _stattic_runtime_id($uploadId, 'upload_id');
    $store = _stattic_runtime_publish_sessions_store($privateRoot, $spaceId);
    _stattic_record_store_ensure($store);
    // The pointer goes first: a pointer at a session that never got claimed is
    // stale and repaired by the next create, but a session without a pointer
    // would be unfindable for as long as it lived once the index is marked
    // complete. A failed pointer write refuses the create before anything is
    // claimed.
    _stattic_runtime_publish_session_index_put($privateRoot, $spaceId, $uploadId, $record);
    if (!_stattic_record_store_claim($store, $uploadId, $record, (int) (strtotime((string) ($record['expires_at'] ?? '')) ?: time()))) {
        $existing = _stattic_record_store_get($store, $uploadId);
        if ($existing === null) {
            _stattic_problem_response(500, 'upload_session_create_failed', 'Could not create the publish session.');
        }
        if (_stattic_runtime_publish_session_expired($existing)) {
            _stattic_problem_response(404, 'upload_not_found', 'Publish session has expired or was released.');
        }
        return $existing;
    }
    _stattic_runtime_publish_session_write_pin($privateRoot, $spaceId, $uploadId, $record);
    return $record;
}

// The version's pointer at its session; expiry mirrors the session's so the
// sweep drops both on one clock.
function _stattic_runtime_publish_session_index_put(string $privateRoot, string $spaceId, string $uploadId, array $session): void
{
    $versionId = $session['version_id'] ?? null;
    if (!is_string($versionId) || !_stattic_runtime_id_valid($versionId)) {
        return;
    }
    $expiresAt = _stattic_record_store_timestamp($session['expires_at'] ?? null)
        ?? time() + STATTIC_RUNTIME_UPLOAD_SESSION_DEFAULT_TTL_SECONDS;
    $index = _stattic_runtime_publish_session_index_store($privateRoot, $spaceId);
    $written = _stattic_record_store_mutate(
        $index,
        $versionId,
        static function (?array $_existing) use ($index, $versionId, $uploadId, $expiresAt): bool {
            _stattic_record_store_put(
                $index,
                $versionId,
                ['upload_id' => $uploadId, 'expires_at' => gmdate('c', $expiresAt)],
            );
            return true;
        },
    );
    if ($written !== true) {
        _stattic_problem_response(503, 'upload_session_index_busy', 'Could not lock the version publish index. Retry shortly.');
    }
}

// Drop the version's pointer only while it still names this session: another
// session for the same version may have been created since. An expired
// session keeps its pointer: the lookup already treats that pointer as stale
// and create repairs it under the space lock, whereas this release runs
// lock-free from the upload lanes and could otherwise drop the pointer a
// concurrent create had just written for its replacement.
function _stattic_runtime_publish_session_index_drop(string $privateRoot, string $spaceId, string $uploadId, ?array $session): void
{
    $versionId = $session['version_id'] ?? null;
    if (!is_string($versionId) || !_stattic_runtime_id_valid($versionId) || _stattic_runtime_publish_session_expired($session)) {
        return;
    }
    $index = _stattic_runtime_publish_session_index_store($privateRoot, $spaceId);
    _stattic_record_store_mutate(
        $index,
        $versionId,
        static function (?array $pointer) use ($index, $versionId, $uploadId): bool {
            if (is_array($pointer) && ($pointer['upload_id'] ?? null) === $uploadId) {
                _stattic_record_store_delete($index, $versionId);
            }
            return true;
        },
    );
}

function _stattic_runtime_publish_session_load(string $privateRoot, string $spaceId, string $uploadId): ?array
{
    $spaceId = _stattic_runtime_id($spaceId, 'space_id');
    $uploadId = _stattic_runtime_id($uploadId, 'upload_id');
    $store = _stattic_runtime_publish_sessions_store($privateRoot, $spaceId);
    $session = _stattic_record_store_get($store, $uploadId);
    if ($session === null) {
        return null;
    }
    if (_stattic_runtime_publish_session_expired($session)) {
        _stattic_runtime_publish_session_release($privateRoot, $spaceId, $uploadId);
        return null;
    }
    return $session;
}

// Releasing ends the session's upload authority and drops its pin. The session
// record itself is kept, expired, with its accepted hashes. An unavailable stripe
// lock means the critical section never ran: retry once, then journal it.
function _stattic_runtime_publish_session_release(string $privateRoot, string $spaceId, string $uploadId): void
{
    $spaceId = _stattic_runtime_id($spaceId, 'space_id');
    $uploadId = _stattic_runtime_id($uploadId, 'upload_id');
    $sessions = _stattic_runtime_publish_sessions_store($privateRoot, $spaceId);
    $release = static function () use ($privateRoot, $spaceId, $uploadId, $sessions): bool {
        return _stattic_record_store_mutate($sessions, $uploadId, static function (?array $session) use ($privateRoot, $spaceId, $uploadId, $sessions): bool {
            _stattic_runtime_publish_session_index_drop($privateRoot, $spaceId, $uploadId, $session);
            if ($session !== null) {
                $now = time();
                $session['expires_at'] = gmdate('c', $now - 1);
                $session['released_at'] = gmdate('c', $now);
                _stattic_runtime_publish_session_store_record($sessions, $uploadId, $session);
            }
            _stattic_record_store_delete(
                _stattic_runtime_publish_pins_store($privateRoot, $spaceId),
                _stattic_runtime_publish_pin_id($uploadId),
            );
            return true;
        }) === true;
    };
    if ($release()) {
        return;
    }
    _stattic_runtime_append_journal($privateRoot, [
        'event' => 'publish_session_release_deferred',
        'space_id' => $spaceId,
        'upload_id' => $uploadId,
        'reason' => 'session_lock_unavailable',
    ]);
}

function _stattic_runtime_publish_session_store_record(array $store, string $uploadId, array $session): array
{
    // Associative decoding loses the distinction between {} and []; the
    // finalizer's accepted-digest map must remain an object when empty.
    $session['accepted'] = _stattic_runtime_json_object(
        is_array($session['accepted'] ?? null) ? $session['accepted'] : []
    );
    _stattic_record_store_put($store, $uploadId, $session);
    return $session;
}

function _stattic_runtime_publish_session_replace(
    string $privateRoot,
    string $spaceId,
    string $uploadId,
    callable $change,
    bool $updatePin = true
): array {
    $store = _stattic_runtime_publish_sessions_store($privateRoot, $spaceId);
    $updated = _stattic_record_store_mutate($store, $uploadId, static function (?array $session) use ($privateRoot, $spaceId, $uploadId, $store, $change, $updatePin): array {
        if ($session === null || _stattic_runtime_publish_session_expired($session)) {
            _stattic_problem_response(404, 'upload_not_found', 'Publish session not found.');
        }
        $next = $change($session);
        if (!is_array($next)) {
            _stattic_problem_response(500, 'upload_session_update_failed', 'Publish session update returned an invalid record.');
        }
        if ($updatePin) {
            // Pin first: a digest established by a path upload or URL fetch must be
            // protected before it becomes an accepted CAS object.
            _stattic_runtime_publish_session_write_pin($privateRoot, $spaceId, $uploadId, $next);
        }
        return _stattic_runtime_publish_session_store_record($store, $uploadId, $next);
    });
    if (!is_array($updated)) {
        _stattic_problem_response(503, 'upload_session_lock_unavailable', 'Publish session is busy.');
    }
    return $updated;
}

// Synchronize lazy-session retention fields under the session stripe lock so
// completeness sees any overlapping final PUT, while skipping disk rewrites
// when retention is unchanged and the blob pin already exists.
function _stattic_runtime_publish_session_sync_retention(
    string $privateRoot,
    string $spaceId,
    string $uploadId,
    array $retainedFiles,
    ?string $reusableVersionId,
    string $retention,
): array {
    $store = _stattic_runtime_publish_sessions_store($privateRoot, $spaceId);
    $pins = _stattic_runtime_publish_pins_store($privateRoot, $spaceId);
    $pinId = _stattic_runtime_publish_pin_id($uploadId);
    $updated = _stattic_record_store_mutate(
        $store,
        $uploadId,
        static function (?array $session) use (
            $privateRoot,
            $spaceId,
            $uploadId,
            $store,
            $pins,
            $pinId,
            $retainedFiles,
            $reusableVersionId,
            $retention,
        ): array {
            if ($session === null) {
                _stattic_problem_response(404, 'upload_not_found', 'Publish session not found.');
            }
            $unchanged = array_key_exists('retained_files', $session)
                && $session['retained_files'] === $retainedFiles
                && array_key_exists('reusable_version_id', $session)
                && $session['reusable_version_id'] === $reusableVersionId
                && ($session['retention'] ?? null) === $retention;
            if ($unchanged && _stattic_record_store_get($pins, $pinId) !== null) {
                return $session;
            }
            $session['retained_files'] = $retainedFiles;
            $session['reusable_version_id'] = $reusableVersionId;
            $session['retention'] = $retention;
            _stattic_runtime_publish_session_write_pin($privateRoot, $spaceId, $uploadId, $session);
            return _stattic_runtime_publish_session_store_record($store, $uploadId, $session);
        },
    );
    if (!is_array($updated)) {
        _stattic_problem_response(503, 'upload_session_lock_unavailable', 'Publish session is busy.');
    }
    return $updated;
}

function _stattic_runtime_publish_session_bind_sha(string $privateRoot, string $spaceId, string $uploadId, string $filePath, string $sha, int $size): array
{
    return _stattic_runtime_publish_session_replace($privateRoot, $spaceId, $uploadId, static function (array $session) use ($filePath, $sha, $size): array {
        $found = false;
        $manifest = is_array($session['manifest'] ?? null) ? $session['manifest'] : [];
        foreach ($manifest as $index => $entry) {
            if (!is_array($entry) || ($entry['path'] ?? null) !== $filePath) {
                continue;
            }
            $found = true;
            if ((int) ($entry['size'] ?? -1) !== $size) {
                _stattic_problem_response(422, 'upload_size_mismatch', 'Fetched file size does not match the manifest.', ['details' => ['path' => $filePath, 'declared_size' => (int) ($entry['size'] ?? -1), 'received_size' => $size]]);
            }
            $declared = is_string($entry['sha256'] ?? null) ? strtolower($entry['sha256']) : '';
            if ($declared !== '' && !hash_equals($declared, $sha)) {
                _stattic_problem_response(422, 'upload_hash_mismatch', 'Fetched file hash does not match the manifest.', ['details' => ['path' => $filePath, 'declared_sha256' => $declared, 'received_sha256' => $sha]]);
            }
            $manifest[$index]['sha256'] = $sha;
            break;
        }
        if (!$found) {
            _stattic_problem_response(422, 'upload_path_not_declared', 'Path ' . $filePath . ' was not declared in this version\'s manifest.', ['details' => ['path' => $filePath]]);
        }
        $session['manifest'] = $manifest;
        return $session;
    });
}

// One outbound transfer per declared path. Persist before the request starts so
// retries and other FPM workers cannot spend the same manifest allowance again.
// Resident declared bytes remain recoverable after a lost response or crash.
function _stattic_runtime_publish_session_claim_url_fetch(string $privateRoot, string $spaceId, string $uploadId, string $filePath): array
{
    $store = _stattic_runtime_publish_sessions_store($privateRoot, $spaceId);
    $decision = _stattic_record_store_mutate($store, $uploadId, static function (?array $session) use ($store, $uploadId, $privateRoot, $spaceId, $filePath): array {
        if ($session === null || _stattic_runtime_publish_session_expired($session)) {
            _stattic_problem_response(404, 'upload_not_found', 'Publish session not found.');
        }
        $entry = _stattic_runtime_declared_upload_file($session, $filePath);
        if ($entry === null) {
            _stattic_problem_response(422, 'upload_path_not_declared', 'Path was not declared in the publish manifest.');
        }
        $sha = is_string($entry['sha256'] ?? null) ? strtolower($entry['sha256']) : '';
        if (_stattic_is_sha256_hex($sha) && _stattic_runtime_blob_size($privateRoot, $spaceId, $sha) === (int) $entry['size']) {
            return ['status' => 'resident', 'entry' => $entry];
        }
        $attempts = is_array($session['url_fetch_attempts'] ?? null) ? $session['url_fetch_attempts'] : [];
        if (isset($attempts[$filePath])) {
            return ['status' => 'already_attempted', 'entry' => $entry];
        }
        $attempts[$filePath] = true;
        $session['url_fetch_attempts'] = $attempts;
        _stattic_runtime_publish_session_store_record($store, $uploadId, $session);
        return ['status' => 'claimed', 'entry' => $entry];
    });
    if (!is_array($decision)) {
        _stattic_problem_response(503, 'upload_session_lock_unavailable', 'Publish session is busy.');
    }
    return $decision;
}

function _stattic_runtime_publish_session_accept(string $privateRoot, string $spaceId, string $uploadId, string $sha, int $size): array
{
    return _stattic_runtime_publish_session_accept_many($privateRoot, $spaceId, $uploadId, [$sha => $size]);
}

/** @param array<string,int> $shas */
function _stattic_runtime_publish_session_accept_many(string $privateRoot, string $spaceId, string $uploadId, array $shas): array
{
    return _stattic_runtime_publish_session_replace($privateRoot, $spaceId, $uploadId, static function (array $session) use ($shas): array {
        $declaredSizes = _stattic_runtime_publish_session_declared_sizes($session);
        $accepted = is_array($session['accepted'] ?? null) ? $session['accepted'] : [];
        foreach ($shas as $sha => $size) {
            if (!array_key_exists($sha, $declaredSizes)) {
                _stattic_problem_response(422, 'upload_sha_not_declared', 'Blob sha256 was not declared in this publish session.', ['details' => ['sha256' => $sha]]);
            }
            if ($declaredSizes[$sha] !== $size) {
                _stattic_problem_response(422, 'upload_size_mismatch', 'Blob size does not match the publish manifest.', ['details' => ['sha256' => $sha, 'declared_size' => $declaredSizes[$sha], 'received_size' => $size]]);
            }
            $accepted[$sha] = $size;
        }
        ksort($accepted, SORT_STRING);
        $session['accepted'] = _stattic_runtime_json_object($accepted);
        return $session;
    }, false);
}

/** @return list<string> */
function _stattic_runtime_publish_session_missing_paths(array $session): array
{
    $accepted = is_array($session['accepted'] ?? null) ? $session['accepted'] : [];
    $missing = [];
    foreach ((is_array($session['manifest'] ?? null) ? $session['manifest'] : []) as $entry) {
        if (!is_array($entry) || !is_string($entry['path'] ?? null)) {
            continue;
        }
        $sha = is_string($entry['sha256'] ?? null) ? strtolower(trim($entry['sha256'])) : '';
        $size = is_int($entry['size'] ?? null) && $entry['size'] >= 0 ? $entry['size'] : -1;
        if (
            $size < 0
            || !_stattic_is_sha256_hex($sha)
            || !array_key_exists($sha, $accepted)
            || !is_int($accepted[$sha])
            || $accepted[$sha] !== $size
        ) {
            $missing[] = $entry['path'];
        }
    }
    return $missing;
}

/** @return list<string> */
function _stattic_runtime_publish_session_missing_cas_paths(string $privateRoot, string $spaceId, array $session): array
{
    $accepted = is_array($session['accepted'] ?? null) ? $session['accepted'] : [];
    $missingCas = [];
    foreach ((is_array($session['manifest'] ?? null) ? $session['manifest'] : []) as $entry) {
        if (!is_array($entry) || !is_string($entry['path'] ?? null)) {
            continue;
        }
        $sha = is_string($entry['sha256'] ?? null) ? strtolower(trim($entry['sha256'])) : '';
        $size = is_int($entry['size'] ?? null) && $entry['size'] >= 0 ? $entry['size'] : -1;
        if (
            $size < 0
            || !_stattic_is_sha256_hex($sha)
            || !array_key_exists($sha, $accepted)
            || !is_int($accepted[$sha])
            || $accepted[$sha] !== $size
        ) {
            continue;
        }
        if (_stattic_runtime_blob_size($privateRoot, $spaceId, $sha) !== $size) {
            $missingCas[] = $entry['path'];
        }
    }
    return $missingCas;
}

function _stattic_runtime_publish_session_require_complete(string $privateRoot, string $spaceId, array $session): void
{
    $missing = _stattic_runtime_publish_session_missing_paths($session);
    if ($missing === []) {
        return;
    }
    // Check accepted manifest entries against CAS before emitting 409 so an
    // un-uploaded sibling never hides server-side CAS storage loss.
    $missingCas = _stattic_runtime_publish_session_missing_cas_paths($privateRoot, $spaceId, $session);
    if ($missingCas !== []) {
        $count = count($missingCas);
        $summary = array_slice($missingCas, 0, 20);
        _stattic_problem_response(
            500,
            'runtime_cas_blob_missing',
            'Accepted version files are missing from runtime storage: ' . implode(', ', $summary) . ($count > 20 ? ', ...' : ''),
            [
                'details' => [
                    'missingPaths' => array_slice($missingCas, 0, 100),
                    'missingCount' => $count,
                ],
            ],
        );
    }
    $count = count($missing);
    $summary = array_slice($missing, 0, 20);
    _stattic_problem_response(
        409,
        'version_upload_incomplete',
        'Version upload has missing files: ' . implode(', ', $summary) . ($count > 20 ? ', ...' : ''),
        [
            'details' => [
                'missingPaths' => array_slice($missing, 0, 100),
                'missingCount' => $count,
                'missingReason' => 'not_uploaded',
            ],
        ],
    );
}

function _stattic_runtime_reject_s3_control_operation(string $allowedMethod): void
{
    if (_stattic_runtime_non_platform_upload_query() !== []) {
        _stattic_runtime_unsupported_s3_operation($allowedMethod);
    }
    foreach (['HTTP_X_AMZ_COPY_SOURCE', 'HTTP_X_AMZ_ACL', 'HTTP_X_AMZ_TAGGING', 'HTTP_X_AMZ_WEBSITE_REDIRECT_LOCATION'] as $header) {
        if (isset($_SERVER[$header]) && (string) $_SERVER[$header] !== '') {
            _stattic_runtime_unsupported_s3_operation($allowedMethod);
        }
    }
}

/** @return list<string> */
function _stattic_runtime_non_platform_upload_query(): array
{
    $unsupported = [];
    foreach (explode('&', (string) ($_SERVER['QUERY_STRING'] ?? '')) as $part) {
        if ($part === '') {
            continue;
        }
        $name = rawurldecode(str_replace('+', '%20', explode('=', $part, 2)[0] ?? ''));
        if (!in_array($name, ['route', 'op', 'upload_id', 'path'], true)) {
            $unsupported[] = $name;
        }
    }
    return $unsupported;
}

function _stattic_runtime_unsupported_s3_operation(string $allowedMethod): never
{
    _stattic_problem_response(405, 'runtime_upload_operation_not_supported', 'Runtime upload only supports publish-session blob, file, and URL-fetch operations.', [], ['Allow' => $allowedMethod]);
}

function _stattic_runtime_upload_claim_session_id(array $claims): string
{
    $uploadId = is_string($claims['deploy_session_id'] ?? null) ? $claims['deploy_session_id'] : '';
    if ($uploadId === '') {
        _stattic_problem_response(403, 'upload_scope_forbidden', 'Upload token requires a deploy_session_id claim.');
    }
    return _stattic_runtime_id($uploadId, 'upload_id');
}

function _stattic_runtime_upload_session(string $privateRoot, string $uploadId, array $claims): array
{
    $uploadId = _stattic_runtime_id($uploadId, 'upload_id');
    $spaceId = is_string($claims['space_id'] ?? null) ? _stattic_runtime_id($claims['space_id'], 'space_id') : '';
    if ($spaceId === '') {
        _stattic_problem_response(403, 'upload_scope_forbidden', 'Upload token requires a space_id claim.');
    }
    $session = _stattic_runtime_publish_session_load($privateRoot, $spaceId, $uploadId);
    if ($session === null) {
        $descriptor = $claims['session'] ?? null;
        if (!is_array($descriptor)) {
            _stattic_problem_response(404, 'upload_not_found', 'Publish session not found.');
        }
        $session = _stattic_runtime_materialize_lazy_upload_session($privateRoot, $uploadId, $claims, $descriptor, false);
    }
    _stattic_runtime_assert_upload_scope($uploadId, $session, $claims);
    return $session;
}

function _stattic_runtime_upload_session_for_space(string $privateRoot, string $spaceId, array $claims): array
{
    $spaceId = _stattic_runtime_id($spaceId, 'space_id');
    $uploadId = _stattic_runtime_upload_claim_session_id($claims);
    if (!is_string($claims['space_id'] ?? null) || !hash_equals($spaceId, $claims['space_id'])) {
        _stattic_problem_response(403, 'upload_scope_forbidden', 'Upload token scope does not match this space.');
    }
    return [$uploadId, _stattic_runtime_upload_session($privateRoot, $uploadId, $claims)];
}

function _stattic_runtime_materialize_lazy_upload_session(string $privateRoot, string $uploadId, array $expected, array $descriptor, bool $includeRetained): array
{
    foreach (['upload_id' => $uploadId, 'space_id' => (string) ($expected['space_id'] ?? ''), 'version_id' => (string) ($expected['version_id'] ?? '')] as $key => $value) {
        $actual = is_string($descriptor[$key] ?? null) ? $descriptor[$key] : '';
        if ($value === '' || !hash_equals($value, $actual)) {
            _stattic_problem_response(403, 'upload_scope_forbidden', 'Upload token session descriptor does not match its scope (field: ' . $key . ').');
        }
    }
    $spaceId = _stattic_runtime_id((string) $expected['space_id'], 'space_id');
    $versionId = _stattic_runtime_id((string) $expected['version_id'], 'version_id');
    if (is_dir(_stattic_version_root($privateRoot, $spaceId, $versionId))) {
        _stattic_problem_response(409, 'version_already_committed', 'Version already exists.');
    }
    $manifest = _stattic_runtime_manifest_files($descriptor['files'] ?? []);
    // The base's identity travels on both lanes, so both charge the ceiling
    // base-aware. The retention INTENT does not travel on the PUT lane, so the
    // record below still keeps its reusable version null there; finalize's own
    // descriptor is what binds retention to a base.
    $declaredReusableVersionId = is_string($descriptor['reusable_version_id'] ?? null)
        ? _stattic_runtime_id($descriptor['reusable_version_id'], 'reusable_version_id')
        : null;
    _stattic_runtime_assert_manifest_total_bytes($manifest, $privateRoot, $spaceId, $declaredReusableVersionId);
    $retained = $includeRetained ? _stattic_runtime_manifest_files($descriptor['retained_files'] ?? [], true) : [];
    $reusableVersionId = $includeRetained ? $declaredReusableVersionId : null;
    $record = [
        'upload_id' => $uploadId,
        'space_id' => $spaceId,
        'version_id' => $versionId,
        'manifest' => $manifest,
        'accepted' => (object) [],
        'created_at' => gmdate('c'),
        'expires_at' => _stattic_runtime_publish_session_expiry($descriptor['expires_at'] ?? null)
            ?? gmdate('c', time() + STATTIC_RUNTIME_UPLOAD_SESSION_DEFAULT_TTL_SECONDS),
        'runtime_instance_id' => is_string($expected['runtime_instance_id'] ?? null) ? $expected['runtime_instance_id'] : null,
        'manifest_hash' => is_string($descriptor['manifest_hash'] ?? null) ? $descriptor['manifest_hash'] : null,
        'retained_files' => $retained,
        'reusable_version_id' => $reusableVersionId,
        // The PUT lane's descriptor carries no retention data; the full one
        // arrives with the finalize body.
        'retention' => $includeRetained
            ? _stattic_runtime_retention_mode($descriptor['retention'] ?? null, $reusableVersionId, $retained)
            : 'none',
        'metadata' => is_array($descriptor['metadata'] ?? null) ? $descriptor['metadata'] : [],
        'lazy' => true,
    ];
    $session = _stattic_runtime_publish_session_create($privateRoot, $spaceId, $uploadId, $record);
    if (($session['space_id'] ?? null) !== $spaceId || ($session['version_id'] ?? null) !== $versionId || ($session['manifest'] ?? null) !== $manifest) {
        _stattic_problem_response(403, 'upload_scope_forbidden', 'Durable publish session does not match the signed session descriptor.');
    }
    return $session;
}

function _stattic_runtime_assert_upload_scope(string $uploadId, array $session, array $claims): void
{
    foreach (['deploy_session_id' => $uploadId, 'space_id' => (string) ($session['space_id'] ?? ''), 'version_id' => (string) ($session['version_id'] ?? '')] as $key => $value) {
        $actual = isset($claims[$key]) ? (string) $claims[$key] : '';
        if ($actual === '' || !hash_equals($value, $actual)) {
            _stattic_problem_response(403, 'upload_scope_forbidden', 'Upload token scope does not match this session (claim: ' . $key . ').');
        }
    }
}

/**
 * The publish's retention intent, taken from the wire and NEVER inferred.
 *
 * 'all':  retain every path of `reusable_version_id`, materialized from that
 *         version's own catalog at finalize, under the space lock.
 * 'list': retain exactly `retained_files`. An EMPTY list is meaningful: it
 *         drops every path the base held.
 * 'none': retain nothing.
 *
 * Absent is legal only when no reusable version is named. Never derive 'all'
 * from "base named + empty list": the runtime has no delete list, so a deleted
 * path is exactly a path missing from the retained set.
 */
function _stattic_runtime_retention_mode(mixed $value, ?string $reusableVersionId, array $retainedFiles): string
{
    $mode = is_string($value) ? $value : null;
    if ($mode === null) {
        if ($reusableVersionId !== null) {
            _stattic_problem_response(422, 'retention_required', 'A reusable version requires an explicit retention mode.');
        }
        $mode = 'none';
    }
    if (!in_array($mode, ['all', 'list', 'none'], true)) {
        _stattic_problem_response(422, 'retention_invalid', 'Retention must be one of: all, list, none.');
    }
    if ($mode !== 'none' && $reusableVersionId === null) {
        _stattic_problem_response(422, 'reusable_version_required', 'Retention requires a reusable version.');
    }
    if ($mode !== 'list' && $retainedFiles !== []) {
        _stattic_problem_response(422, 'retention_invalid', 'Retained files require retention mode "list".');
    }
    return $mode;
}

function _stattic_runtime_manifest_files(mixed $files, bool $allowInternalArtifacts = false): array
{
    if (!is_array($files)) {
        _stattic_problem_response(422, 'invalid_files', 'Version files must be an array.');
    }
    // Nothing downstream re-checks file count or path length, so refuse an
    // unpublishable manifest here, before a session reserves a pin.
    if (count($files) > SPACEFAST_UPLOAD_MAX_FILES) {
        _stattic_problem_response(413, 'manifest_too_many_files', 'Version manifest declares more than ' . SPACEFAST_UPLOAD_MAX_FILES . ' files.', ['details' => ['file_count' => count($files), 'limit' => SPACEFAST_UPLOAD_MAX_FILES]]);
    }
    $normalized = [];
    $seenPaths = [];
    $sizesBySha = [];
    foreach ($files as $file) {
        if (!is_array($file) || !is_string($file['path'] ?? null) || !isset($file['size'])) {
            _stattic_problem_response(422, 'invalid_file', 'Each version file requires path and size.');
        }
        // Sizes arrive as JSON integers or they do not arrive. Coercing is how
        // a declaration gets a size past a ceiling: `(int)` turns "9e99", 1.5
        // and any float beyond PHP_INT_MAX into some plausible number, and the
        // `max(0, ...)` that used to stand here turned a negative declaration
        // into a free path — one that shrinks every aggregate it is summed into.
        if (!is_int($file['size']) || $file['size'] < 0) {
            _stattic_problem_response(422, 'invalid_file', 'Each version file size must be a non-negative integer.', ['details' => ['path' => $file['path']]]);
        }
        $entry = ['path' => _stattic_runtime_file_path($file['path']), 'size' => $file['size']];
        if (!$allowInternalArtifacts || !_stattic_path_is_internal_artifact($entry['path'])) {
            _stattic_runtime_assert_static_upload_path($entry['path']);
        }
        if (strlen($entry['path']) > SPACEFAST_UPLOAD_MAX_PATH_BYTES) {
            _stattic_problem_response(422, 'manifest_path_too_long', 'File paths support up to ' . SPACEFAST_UPLOAD_MAX_PATH_BYTES . ' bytes in canonical form.', ['details' => ['path' => $entry['path'], 'bytes' => strlen($entry['path']), 'limit' => SPACEFAST_UPLOAD_MAX_PATH_BYTES]]);
        }
        if ($entry['size'] > SPACEFAST_UPLOAD_MAX_FILE_BYTES) {
            _stattic_problem_response(413, 'manifest_file_too_large', 'File ' . $entry['path'] . ' exceeds the ' . SPACEFAST_UPLOAD_MAX_FILE_BYTES . ' byte per-file limit.', ['details' => ['path' => $entry['path'], 'size' => $entry['size'], 'limit' => SPACEFAST_UPLOAD_MAX_FILE_BYTES]]);
        }
        if (isset($seenPaths[$entry['path']])) {
            _stattic_problem_response(422, 'manifest_duplicate_path', 'Version manifest declares the same canonical path twice.', ['details' => ['path' => $entry['path']]]);
        }
        $seenPaths[$entry['path']] = true;
        if (is_string($file['sha256'] ?? null)) {
            $sha = strtolower(trim($file['sha256']));
            if (!_stattic_is_sha256_hex($sha)) {
                _stattic_problem_response(422, 'invalid_blob_sha', 'File sha256 is invalid.', ['details' => ['path' => $entry['path']]]);
            }
            if (isset($sizesBySha[$sha]) && $sizesBySha[$sha] !== $entry['size']) {
                _stattic_problem_response(422, 'manifest_sha_size_conflict', 'One sha256 cannot declare multiple sizes.', ['details' => ['sha256' => $sha]]);
            }
            $sizesBySha[$sha] = $entry['size'];
            $entry['sha256'] = $sha;
        }
        if (is_string($file['contentType'] ?? null)) {
            $entry['contentType'] = $file['contentType'];
        }
        $normalized[] = $entry;
    }
    $zeroV2 = array_any($normalized, static fn ($file): bool => str_starts_with($file['path'], '.zero-source/'));
    if ($zeroV2 && array_any($normalized, static fn ($file): bool => str_ends_with(strtolower($file['path']), '.php'))) {
        _stattic_problem_response(422, 'zero_v2_php_uploaded', 'Zero v2 accepts source only; uploaded PHP is forbidden.');
    }
    return $normalized;
}

/**
 * The aggregate ceiling, charged against what a publish DECLARES, before a
 * session record or a pin exists. It is the last-resort boundary for a skipped
 * or compromised control plane, same as the scale ceilings above.
 *
 * Retained declarations never enter the sum: they are advisory, and the
 * finalizer resolves each retained path to its CAS object and owns the
 * authoritative total. But the fresh declaration alone cannot decide this
 * either. The ceiling carries one escape — an already-oversized base may be
 * republished as long as the publish does not grow it — so the verdict depends
 * on what the reusable base materializes. Charging the declaration without it
 * refused exactly the shrinking publish that escape exists for: a 3 GiB base
 * republished as 2.5 GiB never reached the finalizer that would have staged it.
 *
 * So the base is consulted, the same way [`reusable_total_bytes`] in the Rust
 * finalizer consults it — from the base's own catalog, and only for a
 * declaration already over the ceiling, which is the only time it can matter.
 * Recorded sizes, not CAS lengths: a catalog that overstates leaves this side
 * looser than the finalizer, which is the safe direction. The finalizer is the
 * authority and refuses on the real lengths; this side must never be the
 * stricter of the two.
 */
function _stattic_runtime_assert_manifest_total_bytes(array $manifest, string $privateRoot, string $spaceId, ?string $reusableVersionId): void
{
    $total = 0;
    foreach ($manifest as $entry) {
        $total += $entry['size'];
    }
    if ($total <= STATTIC_RUNTIME_VERSION_MAX_TOTAL_BYTES) {
        return;
    }
    $baseTotal = $reusableVersionId === null
        ? null
        : _stattic_runtime_reusable_version_total_bytes($privateRoot, $spaceId, $reusableVersionId);
    if ($baseTotal !== null && $baseTotal > STATTIC_RUNTIME_VERSION_MAX_TOTAL_BYTES && $total <= $baseTotal) {
        return;
    }
    _stattic_problem_response(
        413,
        'version_total_bytes_exceeded',
        'Version manifest declares ' . $total . ' bytes, over the ' . STATTIC_RUNTIME_VERSION_MAX_TOTAL_BYTES . ' byte per-version limit.',
        ['details' => ['total_bytes' => $total, 'limit' => STATTIC_RUNTIME_VERSION_MAX_TOTAL_BYTES, 'base_total_bytes' => $baseTotal]],
    );
}

/**
 * What the reusable version records that it materializes, or null when no such
 * catalog can be read — an absent, unreadable or malformed one proves no
 * nongrowth claim, which is the conservative answer here rather than an error:
 * this is only consulted for a publish already destined for refusal.
 */
function _stattic_runtime_reusable_version_total_bytes(string $privateRoot, string $spaceId, string $reusableVersionId): ?int
{
    $catalog = _stattic_runtime_version_catalog($privateRoot, $spaceId, $reusableVersionId);
    if ($catalog === null) {
        return null;
    }
    $total = 0;
    foreach ($catalog['paths'] as $entry) {
        $source = is_array($entry) ? ($entry['source'] ?? null) : null;
        $size = is_array($source) ? ($source['size'] ?? null) : null;
        if (!is_int($size) || $size < 0) {
            return null;
        }
        $total += $size;
    }
    return $total;
}

// Every ingest lane charges the same per-space slot, but the call point differs
// per handler, so it stays explicit rather than a shared prologue hook.
function _stattic_runtime_upload_admit(string $privateRoot, string $spaceId): void
{
    _stattic_admission_acquire_ingest($privateRoot, $spaceId, STATTIC_RUNTIME_INGEST_CONCURRENCY_PER_SPACE);
}

function _stattic_runtime_declared_upload_file(array $session, string $filePath): ?array
{
    return array_find(
        is_array($session['manifest'] ?? null) ? $session['manifest'] : [],
        static fn (mixed $entry): bool => is_array($entry) && ($entry['path'] ?? null) === $filePath
    );
}

function _stattic_runtime_canonical_upload_path(string $encodedPath): string
{
    $filePath = _stattic_runtime_file_path(rawurldecode($encodedPath));
    $canonicalEncodedPath = str_replace('%2F', '/', rawurlencode($filePath));
    if (!hash_equals($canonicalEncodedPath, $encodedPath)) {
        _stattic_problem_response(403, 'upload_path_not_canonical', 'Upload request path must use canonical encoding.');
    }
    return $filePath;
}

function _stattic_runtime_upload_blobs_have(string $privateRoot, string $spaceId, array $claims): void
{
    [$uploadId, $session] = _stattic_runtime_upload_session_for_space($privateRoot, $spaceId, $claims);
    $body = _stattic_json_body();
    $shas = $body['shas'] ?? null;
    if (!is_array($shas) || !array_is_list($shas)) {
        _stattic_problem_response(422, 'invalid_blob_shas', 'shas must be a JSON array.');
    }
    if (count($shas) > STATTIC_RUNTIME_UPLOAD_HAVE_MAX_SHAS) {
        _stattic_problem_response(413, 'blob_have_too_many_shas', 'Blob negotiation accepts at most 2048 sha256 values.');
    }
    $missing = [];
    $declaredSizes = _stattic_runtime_publish_session_declared_sizes($session);
    $sessionSpaceId = (string) $session['space_id'];
    _stattic_space_cas_gc_lock_with(
        $privateRoot,
        $sessionSpaceId,
        LOCK_SH,
        STATTIC_LOCK_WAIT,
        static function (): never {
            _stattic_problem_response(503, 'runtime_write_lock_unavailable', 'Runtime storage lock is busy.');
        },
        static function () use ($privateRoot, $sessionSpaceId, $uploadId, $shas, $declaredSizes, &$missing): void {
            $accepted = [];
            foreach ($shas as $sha) {
                $sha = is_string($sha) ? strtolower($sha) : '';
                if (!_stattic_is_sha256_hex($sha)) {
                    _stattic_problem_response(422, 'invalid_blob_sha', 'Blob sha256 is invalid.');
                }
                $residentSize = _stattic_runtime_blob_size($privateRoot, $sessionSpaceId, $sha);
                $declaredSize = array_key_exists($sha, $declaredSizes) ? $declaredSizes[$sha] : null;
                // Negotiation answers "must you send this?". A resident object whose
                // length differs from the declared size is one only the publisher can
                // restore: report it missing so the bytes go back in flight, or the
                // finalizer refuses the version and no client action can fix it.
                if ($residentSize === null || ($declaredSize !== null && $residentSize !== $declaredSize)) {
                    $missing[] = $sha;
                } elseif ($declaredSize !== null) {
                    _stattic_runtime_blob_touch_ctime(_stattic_runtime_blob_path($privateRoot, $sessionSpaceId, $sha));
                    $accepted[$sha] = $declaredSize;
                }
            }
            if ($accepted !== []) {
                _stattic_runtime_publish_session_accept_many($privateRoot, $sessionSpaceId, $uploadId, $accepted);
            }
        },
    );
    _stattic_json_response(200, ['missing' => $missing]);
}

// The one upload receipt: verified bytes committed to the CAS, the session
// credited, the ETag echoing the digest.
function _stattic_runtime_upload_accepted(string $privateRoot, string $spaceId, string $uploadId, string $tmpPath, string $sha, int $size): never
{
    _stattic_space_cas_gc_lock_with(
        $privateRoot,
        $spaceId,
        LOCK_SH,
        STATTIC_LOCK_WAIT,
        static function (): never {
            _stattic_problem_response(503, 'runtime_write_lock_unavailable', 'Runtime storage lock is busy.');
        },
        static function () use ($privateRoot, $spaceId, $uploadId, $tmpPath, $sha, $size): void {
            _stattic_runtime_blob_commit_verified($privateRoot, $spaceId, $tmpPath, $sha);
            _stattic_runtime_publish_session_accept($privateRoot, $spaceId, $uploadId, $sha, $size);
        },
    );
    _stattic_runtime_upload_receipt($sha, $size);
}

function _stattic_runtime_upload_receipt(string $sha, int $size): never
{
    header('ETag: "' . $sha . '"', false);
    _stattic_json_response(200, ['ok' => true, 'sha256' => $sha, 'size' => $size]);
}

// Stage-and-verify for both body lanes: bytes staged under the declared size,
// then the staged length reconciled with it. $subject is the identifying detail
// (path or sha256) the problem documents lead with.
//
// @return array{0:string,1:int,2:string} tmp path, received size, sha256
function _stattic_runtime_upload_staged(string $privateRoot, string $noun, array $subject, int $declaredSize, ?string $spaceId = null): array
{
    $streamed = _stattic_runtime_blob_stage_stream($privateRoot, _stattic_request_body_stream(), $declaredSize, 0, $spaceId);
    if (($streamed['ok'] ?? false) !== true) {
        if (($streamed['reason'] ?? null) === 'too_large') {
            _stattic_problem_response(422, 'upload_size_mismatch', $noun . ' exceeds its declared size.', ['details' => $subject + ['declared_size' => $declaredSize, 'received_size' => (int) ($streamed['size'] ?? 0)]]);
        }
        _stattic_problem_response(500, 'upload_write_failed', $noun . ' bytes could not be staged.');
    }
    $tmpPath = (string) $streamed['tmp_path'];
    $receivedSize = (int) $streamed['size'];
    if ($receivedSize !== $declaredSize) {
        unlink($tmpPath);
        _stattic_problem_response(422, 'upload_size_mismatch', $noun . ' size does not match the publish manifest.', ['details' => $subject + ['declared_size' => $declaredSize, 'received_size' => $receivedSize]]);
    }

    return [$tmpPath, $receivedSize, strtolower((string) $streamed['sha256'])];
}

// A refused archive: 413 for a size or count limit, 422 for anything else.
function _stattic_runtime_archive_problem(string $code, string $message, array $details = []): never
{
    _stattic_problem_response(
        str_contains($code, 'too_large') || str_contains($code, 'exceeded') ? 413 : 422,
        $code,
        $message,
        $details === [] ? [] : ['details' => $details],
    );
}

function _stattic_runtime_upload_bulk_cas(string $privateRoot, string $uploadId, array $claims): void
{
    if (!class_exists('ZipArchive')) {
        _stattic_problem_response(503, 'runtime_zip_extension_unavailable', 'Runtime zip support is unavailable.');
    }
    set_time_limit(150);
    $uploadId = _stattic_runtime_id($uploadId, 'upload_id');
    $session = _stattic_runtime_upload_session($privateRoot, $uploadId, $claims);
    $spaceId = (string) $session['space_id'];
    _stattic_runtime_upload_admit($privateRoot, $spaceId);

    $declaredLength = $_SERVER['CONTENT_LENGTH'] ?? null;
    if (!is_string($declaredLength) || preg_match('/\A[1-9][0-9]*\z/', $declaredLength) !== 1) {
        _stattic_problem_response(411, 'bulk_cas_length_required', 'Bulk CAS upload requires Content-Length.');
    }
    if ((int) $declaredLength > STATTIC_RUNTIME_BULK_CAS_MAX_COMPRESSED_BYTES) {
        _stattic_runtime_archive_problem(
            'bulk_cas_archive_too_large',
            'Bulk CAS ZIP exceeds the compressed upload limit.',
            ['size' => (int) $declaredLength, 'limit' => STATTIC_RUNTIME_BULK_CAS_MAX_COMPRESSED_BYTES],
        );
    }
    $stagedArchive = _stattic_runtime_blob_stage_stream(
        $privateRoot,
        _stattic_request_body_stream(),
        STATTIC_RUNTIME_BULK_CAS_MAX_COMPRESSED_BYTES,
        0,
        $spaceId,
    );
    if (($stagedArchive['ok'] ?? false) !== true) {
        if (($stagedArchive['reason'] ?? null) === 'too_large') {
            _stattic_runtime_archive_problem(
                'bulk_cas_archive_too_large',
                'Bulk CAS ZIP exceeds the compressed upload limit.',
                ['limit' => STATTIC_RUNTIME_BULK_CAS_MAX_COMPRESSED_BYTES],
            );
        }
        _stattic_problem_response(500, 'bulk_cas_archive_write_failed', 'Bulk CAS ZIP could not be staged.');
    }
    $archivePath = (string) $stagedArchive['tmp_path'];
    $stagedBlobs = [];
    register_shutdown_function(static function () use ($archivePath, &$stagedBlobs): void {
        if (is_file($archivePath)) unlink($archivePath);
        foreach ($stagedBlobs as $staged) {
            $tmpPath = is_array($staged) ? ($staged['tmp_path'] ?? null) : null;
            if (is_string($tmpPath) && is_file($tmpPath)) unlink($tmpPath);
        }
    });
    if ((int) ($stagedArchive['size'] ?? -1) !== (int) $declaredLength) {
        _stattic_runtime_archive_problem(
            'bulk_cas_size_mismatch',
            'Bulk CAS ZIP size does not match Content-Length.',
            ['declared_size' => (int) $declaredLength, 'received_size' => (int) ($stagedArchive['size'] ?? -1)],
        );
    }

    $archive = new ZipArchive();
    if ($archive->open($archivePath, ZipArchive::RDONLY) !== true || $archive->numFiles < 1) {
        _stattic_runtime_archive_problem('bulk_cas_archive_invalid', 'Bulk CAS upload must be a non-empty ZIP archive.');
    }
    if ($archive->numFiles > STATTIC_RUNTIME_BULK_CAS_MAX_BLOBS) {
        _stattic_runtime_archive_problem(
            'bulk_cas_blob_count_exceeded',
            'Bulk CAS ZIP contains too many blobs.',
            ['count' => $archive->numFiles, 'limit' => STATTIC_RUNTIME_BULK_CAS_MAX_BLOBS],
        );
    }
    $declaredSizes = _stattic_runtime_publish_session_declared_sizes($session);
    $entries = [];
    $expandedBytes = 0;
    for ($index = 0; $index < $archive->numFiles; $index++) {
        $stat = $archive->statIndex($index, ZipArchive::FL_UNCHANGED);
        if (!is_array($stat) || !is_string($stat['name'] ?? null)) {
            _stattic_runtime_archive_problem('bulk_cas_archive_invalid', 'Bulk CAS ZIP contains unreadable entry metadata.');
        }
        $sha = (string) $stat['name'];
        if (preg_match('/\A[a-f0-9]{64}\z/D', $sha) !== 1) {
            _stattic_runtime_archive_problem(
                'bulk_cas_entry_invalid',
                'Bulk CAS ZIP entries must be named by their lowercase SHA-256.',
                ['entry' => $sha],
            );
        }
        if (isset($entries[$sha])) {
            _stattic_runtime_archive_problem(
                'bulk_cas_blob_duplicate',
                'Bulk CAS ZIP contains the same blob twice.',
                ['sha256' => $sha],
            );
        }
        $size = (int) ($stat['size'] ?? -1);
        if ($size < 0 || !array_key_exists($sha, $declaredSizes)) {
            _stattic_runtime_archive_problem(
                'bulk_cas_blob_not_declared',
                'Bulk CAS ZIP contains a blob that this publish session did not declare.',
                ['sha256' => $sha],
            );
        }
        if ($declaredSizes[$sha] !== $size) {
            _stattic_runtime_archive_problem(
                'bulk_cas_blob_size_mismatch',
                'Bulk CAS ZIP entry size does not match the publish manifest.',
                ['sha256' => $sha, 'declared_size' => $declaredSizes[$sha], 'received_size' => $size],
            );
        }
        if ((int) ($stat['encryption_method'] ?? ZipArchive::EM_NONE) !== ZipArchive::EM_NONE) {
            _stattic_runtime_archive_problem('bulk_cas_entry_invalid', 'Bulk CAS ZIP cannot contain encrypted entries.', ['sha256' => $sha]);
        }
        $expandedBytes += $size;
        if ($expandedBytes > STATTIC_RUNTIME_BULK_CAS_MAX_EXPANDED_BYTES) {
            _stattic_runtime_archive_problem(
                'bulk_cas_expanded_size_exceeded',
                'Bulk CAS ZIP expands beyond the upload limit.',
                ['size' => $expandedBytes, 'limit' => STATTIC_RUNTIME_BULK_CAS_MAX_EXPANDED_BYTES],
            );
        }
        $entries[$sha] = ['index' => $index, 'size' => $size];
    }

    foreach ($entries as $sha => $entry) {
        $stream = $archive->getStreamIndex((int) $entry['index'], ZipArchive::FL_UNCHANGED);
        if (!is_resource($stream)) {
            _stattic_runtime_archive_problem('bulk_cas_archive_invalid', 'Bulk CAS ZIP entry could not be read.', ['sha256' => $sha]);
        }
        $staged = _stattic_runtime_blob_stage_stream($privateRoot, $stream, (int) $entry['size'], 0, $spaceId);
        if (($staged['ok'] ?? false) !== true || (int) ($staged['size'] ?? -1) !== (int) $entry['size']) {
            _stattic_runtime_archive_problem('bulk_cas_blob_size_mismatch', 'Bulk CAS ZIP entry bytes do not match their declared size.', ['sha256' => $sha]);
        }
        $actualSha = strtolower((string) ($staged['sha256'] ?? ''));
        if (!hash_equals($sha, $actualSha)) {
            _stattic_runtime_archive_problem(
                'bulk_cas_blob_sha_mismatch',
                'Bulk CAS ZIP entry bytes do not match their SHA-256 name.',
                ['declared_sha256' => $sha, 'received_sha256' => $actualSha],
            );
        }
        $stagedBlobs[$sha] = ['tmp_path' => (string) $staged['tmp_path'], 'size' => (int) $staged['size']];
    }
    $archive->close();
    unlink($archivePath);

    $accepted = [];
    _stattic_space_cas_gc_lock_with(
        $privateRoot,
        $spaceId,
        LOCK_SH,
        STATTIC_LOCK_WAIT,
        static function (): never {
            _stattic_problem_response(503, 'runtime_write_lock_unavailable', 'Runtime storage lock is busy.');
        },
        static function () use ($privateRoot, $spaceId, $uploadId, $stagedBlobs, &$accepted): void {
            foreach ($stagedBlobs as $sha => $staged) {
                _stattic_runtime_blob_commit_verified($privateRoot, $spaceId, (string) $staged['tmp_path'], $sha);
                $accepted[$sha] = (int) $staged['size'];
            }
            _stattic_runtime_publish_session_accept_many($privateRoot, $spaceId, $uploadId, $accepted);
        },
    );
    _stattic_json_response(200, [
        'ok' => true,
        'accepted' => ['blobs' => count($accepted), 'bytes' => array_sum($accepted)],
    ]);
}

// Shared prelude of both file lanes: resolves a path-addressed upload to its
// session, space and declared entry, admission included.
//
// @return array{0:string,1:string,2:string,3:array} upload id, space id, path, entry
function _stattic_runtime_upload_file_target(string $privateRoot, string $uploadId, string $encodedPath, array $claims): array
{
    $uploadId = _stattic_runtime_id($uploadId, 'upload_id');
    $session = _stattic_runtime_upload_session($privateRoot, $uploadId, $claims);
    $spaceId = (string) $session['space_id'];
    $filePath = _stattic_runtime_canonical_upload_path($encodedPath);
    $entry = _stattic_runtime_declared_upload_file($session, $filePath);
    if ($entry === null) {
        _stattic_problem_response(422, 'upload_path_not_declared', 'Path ' . $filePath . ' was not declared in this version\'s manifest.', ['details' => ['path' => $filePath]]);
    }
    _stattic_runtime_upload_admit($privateRoot, $spaceId);

    return [$uploadId, $spaceId, $filePath, $entry];
}

function _stattic_runtime_upload_blob(string $privateRoot, string $spaceId, string $sha, array $claims): void
{
    $spaceId = _stattic_runtime_id($spaceId, 'space_id');
    $sha = strtolower(trim($sha));
    if (!_stattic_is_sha256_hex($sha)) {
        _stattic_problem_response(422, 'invalid_blob_sha', 'Blob sha256 is invalid.');
    }
    [$uploadId, $session] = _stattic_runtime_upload_session_for_space($privateRoot, $spaceId, $claims);
    $declaredSize = _stattic_runtime_publish_session_declared_sizes($session)[$sha] ?? null;
    if ($declaredSize === null || $declaredSize < 0) {
        _stattic_problem_response(422, 'upload_sha_not_declared', 'Blob sha256 was not declared in this publish session.', ['details' => ['sha256' => $sha]]);
    }
    _stattic_runtime_upload_admit($privateRoot, $spaceId);
    [$tmpPath, $receivedSize, $actualSha] = _stattic_runtime_upload_staged($privateRoot, 'Blob', ['sha256' => $sha], $declaredSize, $spaceId);
    if (!hash_equals($sha, $actualSha)) {
        unlink($tmpPath);
        _stattic_problem_response(422, 'upload_hash_mismatch', 'Blob bytes do not match the URL sha256.', ['details' => ['declared_sha256' => $sha, 'received_sha256' => $actualSha]]);
    }
    _stattic_runtime_upload_accepted($privateRoot, $spaceId, $uploadId, $tmpPath, $sha, $receivedSize);
}

function _stattic_runtime_upload_file(string $privateRoot, string $uploadId, string $encodedPath, array $claims): void
{
    [$uploadId, $spaceId, $filePath, $entry] = _stattic_runtime_upload_file_target($privateRoot, $uploadId, $encodedPath, $claims);
    [$tmpPath, $receivedSize, $sha] = _stattic_runtime_upload_staged($privateRoot, 'File', ['path' => $filePath], (int) $entry['size'], $spaceId);
    _stattic_runtime_publish_session_bind_sha($privateRoot, $spaceId, $uploadId, $filePath, $sha, $receivedSize);
    _stattic_runtime_upload_accepted($privateRoot, $spaceId, $uploadId, $tmpPath, $sha, $receivedSize);
}

function _stattic_runtime_fetch_url_from_body(): array
{
    $body = _stattic_json_body();
    $url = is_string($body['url'] ?? null) ? trim($body['url']) : '';
    if ($url === '') {
        _stattic_problem_response(400, 'upload_source_url_required', 'URL upload requires a non-empty url.');
    }
    return _stattic_runtime_assert_fetch_url($url);
}

function _stattic_runtime_assert_fetch_url(string $url): array
{
    $parts = parse_url($url);
    $scheme = is_array($parts) && is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : '';
    $host = is_array($parts) && is_string($parts['host'] ?? null) ? trim($parts['host']) : '';
    if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
        _stattic_problem_response(422, 'upload_source_url_invalid', 'URL uploads require an absolute HTTPS URL without credentials.');
    }
    $port = (int) ($parts['port'] ?? 443);
    if ($port < 1 || $port > 65535 || !_stattic_egress_host_allowed($host, $port, STATTIC_EGRESS_SCOPE_OPEN)) {
        _stattic_problem_response(422, 'upload_source_url_forbidden', 'URL upload host is not allowed.');
    }
    return ['url' => $url, 'host' => $host, 'port' => $port];
}

function _stattic_runtime_resolve_fetch_url(array $source): array
{
    $host = $source['host'];
    $port = $source['port'];
    $ips = _stattic_egress_resolve_public_ips($host, $port);
    if ($ips === null) {
        _stattic_problem_response(422, 'upload_source_url_unresolvable', 'URL upload host could not be resolved.');
    }
    return ['url' => $source['url'], 'resolve' => _stattic_egress_curl_resolve_entries($host, $port, $ips)];
}

function _stattic_runtime_stream_url_to_tmp(array $source, string $tmpPath, int $limit): array
{
    $sink = _stattic_runtime_stream_sink_open($tmpPath, $limit, 0, 'x+b');
    if ($sink === false) {
        _stattic_problem_response(500, 'upload_write_failed', 'Could not stage fetched bytes.');
    }
    $status = 0;
    $tooLarge = false;
    $result = _stattic_http_request([
        'url' => (string) $source['url'],
        'headers' => ['Accept: */*', 'User-Agent: Spacefast-Runtime-Upload/1'],
        'connect_timeout' => STATTIC_RUNTIME_UPLOAD_SOURCE_URL_CONNECT_TIMEOUT_SECONDS,
        'timeout' => STATTIC_RUNTIME_UPLOAD_SOURCE_URL_TIMEOUT_SECONDS,
        'resolve' => is_array($source['resolve'] ?? null) ? $source['resolve'] : [],
        'on_headers' => static function (int $responseStatus, array $headerPairs) use (&$status, &$tooLarge, $limit): bool {
            $status = $responseStatus;
            if ($status < 200 || $status >= 300) {
                return false;
            }
            foreach ($headerPairs as [$name, $value]) {
                if (strtolower($name) === 'content-length' && preg_match('/^[0-9]+$/', trim($value)) === 1 && (int) $value > $limit) {
                    $tooLarge = true;
                    return false;
                }
            }
            return true;
        },
        'sink' => static function (string $chunk) use ($sink, &$status, &$tooLarge): bool {
            if ($status < 200 || $status >= 300) {
                return false;
            }
            if (_stattic_runtime_stream_sink_write($sink, $chunk) === false) {
                $tooLarge = $sink->reason === 'too_large';
                return false;
            }
            return true;
        },
    ]);
    $streamed = $tooLarge ? _stattic_runtime_stream_sink_abort($sink, 'too_large') : _stattic_runtime_stream_sink_finish($sink);
    if ($tooLarge) {
        _stattic_problem_response(422, 'upload_size_mismatch', 'Fetched file exceeds the declared size.');
    }
    if (($streamed['ok'] ?? false) !== true) {
        _stattic_problem_response(500, 'upload_write_failed', 'Fetched bytes could not be written.');
    }
    if (($result['error'] ?? null) !== null || $status < 200 || $status >= 300) {
        unlink((string) $streamed['tmp_path']);
        _stattic_problem_response(422, 'upload_source_url_fetch_failed', 'Source URL did not return a successful response.');
    }
    return $streamed;
}

function _stattic_runtime_upload_file_from_url(string $privateRoot, string $uploadId, string $encodedPath, array $claims): void
{
    [$uploadId, $spaceId, $filePath, $entry] = _stattic_runtime_upload_file_target($privateRoot, $uploadId, $encodedPath, $claims);
    $declaredSha = is_string($entry['sha256'] ?? null) ? strtolower($entry['sha256']) : '';
    if (_stattic_is_sha256_hex($declaredSha)) {
        $acceptedResident = _stattic_space_cas_gc_lock_with(
            $privateRoot,
            $spaceId,
            LOCK_SH,
            STATTIC_LOCK_WAIT,
            static function (): never {
                _stattic_problem_response(503, 'runtime_write_lock_unavailable', 'Runtime storage lock is busy.');
            },
            static function () use ($privateRoot, $spaceId, $uploadId, $declaredSha, $entry): bool {
                if (_stattic_runtime_blob_size($privateRoot, $spaceId, $declaredSha) !== (int) $entry['size']) {
                    return false;
                }
                _stattic_runtime_blob_touch_ctime(_stattic_runtime_blob_path($privateRoot, $spaceId, $declaredSha));
                _stattic_runtime_publish_session_accept($privateRoot, $spaceId, $uploadId, $declaredSha, (int) $entry['size']);
                return true;
            },
        );
        if ($acceptedResident === true) {
            _stattic_runtime_upload_receipt($declaredSha, (int) $entry['size']);
        }
    }
    $source = _stattic_runtime_fetch_url_from_body();
    $decision = _stattic_runtime_publish_session_claim_url_fetch($privateRoot, $spaceId, $uploadId, $filePath);
    $entry = $decision['entry'];
    if ($decision['status'] === 'resident') {
        $sha = strtolower((string) $entry['sha256']);
        _stattic_space_cas_gc_lock_with(
            $privateRoot,
            $spaceId,
            LOCK_SH,
            STATTIC_LOCK_WAIT,
            static function (): never {
                _stattic_problem_response(503, 'runtime_write_lock_unavailable', 'Runtime storage lock is busy.');
            },
            static function () use ($privateRoot, $spaceId, $uploadId, $sha, $entry): void {
                _stattic_runtime_blob_touch_ctime(_stattic_runtime_blob_path($privateRoot, $spaceId, $sha));
                _stattic_runtime_publish_session_accept($privateRoot, $spaceId, $uploadId, $sha, (int) $entry['size']);
            },
        );
        _stattic_runtime_upload_receipt($sha, (int) $entry['size']);
    }
    if ($decision['status'] === 'already_attempted') {
        _stattic_problem_response(409, 'upload_source_url_fetch_failed', 'This path has already used its source URL fetch. Upload its bytes directly or start a new publish session.');
    }
    $source = _stattic_runtime_resolve_fetch_url($source);
    $stagingRoot = $privateRoot . '/runtime/blob-staging';
    _stattic_runtime_mkdir($stagingRoot);
    $tmpPath = $stagingRoot . '/space+' . $spaceId . '+url+' . bin2hex(random_bytes(12)) . '.tmp';
    // Problem documents exit the process, and PHP does not unwind `finally`
    // through exit(), so only a shutdown hook reclaims the staged bytes. On
    // success the file has already been renamed away.
    register_shutdown_function(static function () use ($tmpPath): void {
        if (is_file($tmpPath)) {
            unlink($tmpPath);
        }
    });
    $streamed = _stattic_runtime_stream_url_to_tmp($source, $tmpPath, (int) $entry['size']);
    $sha = strtolower((string) $streamed['sha256']);
    $size = (int) $streamed['size'];
    _stattic_runtime_publish_session_bind_sha($privateRoot, $spaceId, $uploadId, $filePath, $sha, $size);
    _stattic_runtime_upload_accepted($privateRoot, $spaceId, $uploadId, (string) $streamed['tmp_path'], $sha, $size);
}
