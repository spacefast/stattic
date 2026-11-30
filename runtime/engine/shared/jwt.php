<?php
declare(strict_types=1);

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/record-store.php';

// _stattic_base64url_encode/_decode live in shared/context.php.

function _stattic_jwt_parse(string $token): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    [$encodedHeader, $encodedClaims, $encodedSignature] = $parts;
    $header = json_decode(_stattic_base64url_decode($encodedHeader), true);
    $claims = json_decode(_stattic_base64url_decode($encodedClaims), true);
    if (!is_array($header) || !is_array($claims)) {
        return null;
    }
    return [
        'header' => $header,
        'claims' => $claims,
        'signing_input' => $encodedHeader . '.' . $encodedClaims,
        'signature' => _stattic_base64url_decode($encodedSignature),
    ];
}

// Length-guard both key and signature: sodium throws on a wrong-length argument,
// which would crash instead of failing closed.
function _stattic_jwt_ed25519_valid(string $signingInput, string $signatureRaw, string $publicKeyRaw): bool
{
    if (strlen($publicKeyRaw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
        return false;
    }
    if (strlen($signatureRaw) !== SODIUM_CRYPTO_SIGN_BYTES) {
        return false;
    }
    return sodium_crypto_sign_verify_detached($signatureRaw, $signingInput, $publicKeyRaw);
}

function _stattic_runtime_instance_id(): string
{
    return _stattic_config_value('SPACEFAST_RUNTIME_INSTANCE_ID');
}

function _stattic_runtime_api_base_url(): string
{
    $value = rtrim(_stattic_config_value('SPACEFAST_API_BASE_URL'), '/');
    return filter_var($value, FILTER_VALIDATE_URL) ? $value : '';
}

// Local JWKS first so verification needs no call back to the API: self-hosted
// sets SPACEFAST_RUNTIME_JWKS_PATH; WP.Cloud pushes SPACEFAST_RUNTIME_JWKS_B64
// through Atomic persistent data. `$allowFetch` is the management lane's flag.
// The public serving lane never makes a visitor wait on an outbound HTTPS round
// trip for a key: it reads local/cached only and denies when neither answers.
function _stattic_runtime_jwks(string $privateRoot, bool $allowFetch, ?string &$reason = null, bool $readOnly = false): ?array
{
    $cachePath = $privateRoot . '/runtime/jwks.json';
    $jwksPath = _stattic_config_value('SPACEFAST_RUNTIME_JWKS_PATH');
    if ($jwksPath !== '' && is_file($jwksPath)) {
        $decoded = _stattic_runtime_read_json($jwksPath);
        if (is_array($decoded) && is_array($decoded['keys'] ?? null)) {
            return $decoded;
        }
    }
    $configuredB64 = _stattic_config_value('SPACEFAST_RUNTIME_JWKS_B64');
    if ($configuredB64 !== '') {
        $raw = base64_decode($configuredB64, true);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (_stattic_runtime_jwks_usable($decoded)) {
            // Provider persistent data is available on management/bootstrap
            // requests, not on the no-WordPress public serving lane. Persist
            // the configured source so the extensionless blob gate can verify
            // later scan requests without provider data or a network fetch.
            $cached = _stattic_runtime_read_json($cachePath);
            $persistentRuntimeRoot = str_ends_with(
                rtrim(str_replace('\\', '/', $privateRoot), '/'),
                '/.stattic/storage'
            );
            if (
                !$readOnly
                && $persistentRuntimeRoot
                && (($cached['source'] ?? null) !== 'configured' || ($cached['jwks'] ?? null) !== $decoded)
            ) {
                if (_stattic_runtime_mkdir_soft(dirname($cachePath))) {
                    _stattic_runtime_write_json_atomic($cachePath, [
                        'source' => 'configured',
                        'jwks' => $decoded,
                    ]);
                }
            }
            return $decoded;
        }
    }
    $cached = _stattic_runtime_read_json($cachePath);
    // Only a usable key set is honoured: a doc that was garbage when written must
    // not keep answering 401 for the full cache window.
    if (
        is_array($cached)
        && (
            ($cached['source'] ?? null) === 'configured'
            || (isset($cached['fetched_at']) && (time() - (int) $cached['fetched_at']) < 300)
        )
        && _stattic_runtime_jwks_usable($cached['jwks'] ?? null)
    ) {
        return $cached['jwks'];
    }
    if ($readOnly || !$allowFetch) {
        $reason = 'key_missing';
        return null;
    }

    // The box's one outbound read, under its one reservation and floor.
    $held = null;
    $jwks = _stattic_runtime_reserved_jwks_fetch($privateRoot, $reason, $held);
    if ($jwks === null) {
        // Throttled behind another worker's read: the record that read left,
        // taken under the reservation, so its keys and its reason agree.
        return is_array($held) && _stattic_runtime_jwks_usable($held['jwks'] ?? null)
            && (time() - (int) ($held['fetched_at'] ?? 0)) < 300
            ? $held['jwks']
            : null;
    }
    if (_stattic_runtime_mkdir_soft(dirname($cachePath))) {
        _stattic_runtime_write_json_atomic($cachePath, ['fetched_at' => time(), 'jwks' => $jwks]);
    }
    return $jwks;
}

// The API's published key set over https, or null with `$reason`. https only:
// the JWKS is the runtime's trust anchor, so a cleartext fetch, tamperable in
// flight, is refused even when the API base is http. A malformed or empty
// response is a failed fetch, never a document worth keeping.
function _stattic_runtime_fetch_platform_jwks(?string &$reason = null): ?array
{
    require_once __DIR__ . '/http.php';

    $apiBaseUrl = _stattic_runtime_api_base_url();
    if ($apiBaseUrl === '') {
        $reason = 'api_base_url_missing';
        return null;
    }
    $result = _stattic_http_request([
        'url' => $apiBaseUrl . '/.well-known/spacefast-runtime-jwks.json',
        'schemes' => ['https'],
        'max_body_bytes' => 262144,
        'connect_timeout_ms' => 2000,
        'timeout_ms' => 3000,
    ]);
    $jwks = $result['ok'] ? json_decode($result['body'], true) : null;
    if (!_stattic_runtime_jwks_usable($jwks)) {
        $reason = 'jwks_fetch_failed';
        return null;
    }
    return $jwks;
}

// The one trust path for platform keys on a box: the API's published JWKS.
// The local copies (provider persistent data, a JWKS file, the jwks.json
// cache, a route's `visitor_jwks`) are what the box was given at install or at
// its last route write; none of them learns a rotation key or forgets a
// retired one. So:
//
//   - a management or upload token whose kid no copy knows makes the box read
//     the published set (at most once a minute, short timeout); after that the
//     management lane rereads it once it is an hour old, and a failed read
//     keeps the last good set;
//   - once a box holds a fetched set, that set decides: a local key verifies
//     only while the set still publishes it under the same kid, and a key in
//     the set verifies even if no local copy has it yet;
//   - serving lanes (visitor, blob gate) only read the fetched set, never
//     wait on the network;
//   - before its first fetch a box trusts its local copies, as it always did.
//
// Kept apart from jwks.json, so an engine rolled back to an older release reads
// its own cache exactly as it wrote it.
const STATTIC_PLATFORM_JWKS_REFRESH_SECONDS = 3600;
const STATTIC_PLATFORM_JWKS_RETRY_FLOOR_SECONDS = 60;

function _stattic_runtime_platform_jwks_path(string $privateRoot): string
{
    return $privateRoot . '/runtime/platform-jwks.json';
}

/**
 * The fetched platform keys, or null before this box's first fetch.
 * `$refresh`: 'none' reads only; 'stale' rereads a set this box already holds
 * once it is an hour old; 'unknown_kid' reads it now. Either waits a minute
 * after any attempt.
 *
 * A set on disk this box can't read, or a record of a completed read that
 * holds no usable set, is never fetched over (the last good set would be
 * lost). On a lane that may fetch (`$strict`, or `$refresh` other than
 * 'none') it answers no keys and `jwks_fetch_failed`, retryable, so a key the
 * set retired never verifies from the local anchors. A lane that never
 * fetches (serving: visitor, blob gate, Functions) sees it as it always did,
 * no fetched set yet, so its local keys still decide.
 *
 * @return list<array>|null
 */
function _stattic_runtime_platform_jwks(string $privateRoot, string $refresh = 'none', ?string &$reason = null, bool $strict = false): ?array
{
    if ($privateRoot === '') {
        return null;
    }
    $path = _stattic_runtime_platform_jwks_path($privateRoot);
    $cached = _stattic_runtime_platform_jwks_record($path);
    $strict = $strict || $refresh !== 'none';
    if ($cached === false && $strict) {
        $reason = 'jwks_fetch_failed';
        return [];
    }
    $cached = is_array($cached) ? $cached : [];
    $keys = _stattic_runtime_jwks_usable($cached['jwks'] ?? null) ? array_values($cached['jwks']['keys']) : null;
    $now = time();
    $due = $refresh !== 'none'
        && $now - (int) ($cached['attempted_at'] ?? 0) >= STATTIC_PLATFORM_JWKS_RETRY_FLOOR_SECONDS
        && (
            $refresh === 'unknown_kid'
            || ($keys !== null && $now - (int) ($cached['fetched_at'] ?? 0) >= STATTIC_PLATFORM_JWKS_REFRESH_SECONDS)
        );
    // A stale refresh of a key the box already trusts has nothing to wait
    // for: before the first fetch the local anchors decide, and a fresh set
    // still holding the key verifies it now. Only an hour-old set waits.
    $mustWait = $refresh === 'unknown_kid'
        || ($refresh === 'stale' && $keys !== null
            && $now - (int) ($cached['fetched_at'] ?? 0) >= STATTIC_PLATFORM_JWKS_REFRESH_SECONDS);
    if ($mustWait && $now - (int) ($cached['attempted_at'] ?? 0) < STATTIC_PLATFORM_JWKS_RETRY_FLOOR_SECONDS) {
        // A read was made inside the floor, or is in flight now. Wait for its
        // reservation, then answer what that read found: its keys, and its
        // failure reason if it failed, so every worker agrees on one read.
        if (getenv('SPACEFAST_RUNTIME_TEST_MODE') === '1') {
            // Test fixtures release an in-flight read only once a waiter is here.
            @touch($path . '.waiting');
        }
        $lock = _stattic_lock_acquire($path . '.lock', STATTIC_LOCK_WAIT);
        if ($lock !== false) {
            _stattic_lock_release($lock);
        }
        $reread = _stattic_runtime_platform_jwks_record($path);
        if ($reread === false) {
            // The read just landed may have retired a key the earlier copy held.
            $reason = 'jwks_fetch_failed';
            return [];
        }
        $reread = is_array($reread) ? $reread : [];
        // Nothing proves a key is gone after a read that did not succeed, so
        // the answer stays retryable.
        $reason = _stattic_runtime_platform_jwks_failure($reread) ?? $reason;
        return _stattic_runtime_jwks_usable($reread['jwks'] ?? null)
            ? array_values($reread['jwks']['keys'])
            : $keys;
    }
    if (!$due) {
        // The read this answer comes from also says whether it succeeded, so
        // a caller never needs a second read that might not match.
        if ($strict && $cached !== []) {
            $reason ??= _stattic_runtime_platform_jwks_failure($cached);
        }
        return $keys;
    }
    // The reservation creates the directory, and answers its failure. Under
    // it, the keys the set now holds and how its latest read went are one
    // answer: a failed read keeps the last good set, and its reason.
    $held = null;
    $fetched = _stattic_runtime_reserved_jwks_fetch($privateRoot, $reason, $held);
    if ($fetched !== null) {
        return array_values($fetched['keys']);
    }
    if ($held === false) {
        $reason ??= 'jwks_fetch_failed';
        return [];
    }
    return is_array($held) && _stattic_runtime_jwks_usable($held['jwks'] ?? null)
        ? array_values($held['jwks']['keys'])
        : $keys;
}

/**
 * The platform-key record as stored: null only when the file verifiably does
 * not exist; false when it can't be read or isn't a record an engine writes;
 * otherwise the record. Engines write exactly two shapes: a completed read
 * (`fetched_at` and a usable `jwks`, maybe `attempted_at` / `failed_reason`)
 * and an attempt with no read completed yet (`attempted_at`, maybe
 * `failed_reason`, no `fetched_at` or `jwks`). Anything else, a JSON `null`,
 * a list, `{}`, or a completed read with no usable set, is damage, and damage
 * never reads as "no set" (that would let the local anchors decide, including
 * a key the last set retired).
 */
function _stattic_runtime_platform_jwks_record(string $path): array|false|null
{
    if (!is_file($path) && _sf_path_verifiably_absent($path)) {
        return null;
    }
    $record = _stattic_runtime_read_json($path);
    if (!is_array($record) || array_is_list($record)) {
        return false;
    }
    // A read fails only one of two ways (`_stattic_runtime_fetch_platform_jwks`).
    if (
        array_key_exists('failed_reason', $record)
        && !in_array($record['failed_reason'], ['jwks_fetch_failed', 'api_base_url_missing'], true)
    ) {
        return false;
    }
    if (array_key_exists('fetched_at', $record)) {
        return array_diff(array_keys($record), ['fetched_at', 'attempted_at', 'jwks', 'failed_reason']) === []
            && is_int($record['fetched_at']) && _stattic_runtime_jwks_usable($record['jwks'] ?? null)
            && (!array_key_exists('attempted_at', $record) || is_int($record['attempted_at']))
            ? $record
            : false;
    }
    return array_diff(array_keys($record), ['attempted_at', 'failed_reason']) === []
        && is_int($record['attempted_at'] ?? null)
        ? $record
        : false;
}

/**
 * Why the latest read of the published set, as `$record` shows it, did not
 * succeed: its recorded reason, or `jwks_fetch_failed` for an attempt with no
 * outcome after the last good read (a worker stopped mid-read, or an older
 * engine recorded only the attempt). Null when the latest read succeeded.
 */
function _stattic_runtime_platform_jwks_failure(array $record): ?string
{
    if (is_string($record['failed_reason'] ?? null)) {
        return $record['failed_reason'];
    }
    return (int) ($record['attempted_at'] ?? 0) > (int) ($record['fetched_at'] ?? 0) ? 'jwks_fetch_failed' : null;
}

/**
 * The box's one outbound JWKS read. Every path that reads the published set
 * (the bootstrap read and the platform-set refresh) takes the same
 * reservation and the platform set's own attempt clock (`attempted_at` in
 * platform-jwks.json), recorded before the network is touched: requests that
 * all meet an unknown kid, on any lane, make one call to the API between them,
 * and at most one a minute; the rest wait for that call and use its answer.
 */
/**
 * `$held` receives the record the reservation leaves on disk when no set was
 * fetched: the one it found inside the retry floor, the one it wrote after a
 * failed read, false when the record can't be read, or null when there is
 * none. It is read under the reservation, so it and `$reason` describe the
 * same read.
 */
function _stattic_runtime_reserved_jwks_fetch(string $privateRoot, ?string &$reason = null, array|false|null &$held = null): ?array
{
    $held = null;
    $path = _stattic_runtime_platform_jwks_path($privateRoot);
    if (!_stattic_runtime_mkdir_soft(dirname($path))) {
        $reason = 'jwks_fetch_failed';
        return null;
    }
    // Wait, never refuse: a request that meets the new kid while another
    // worker is reading the set must not answer its valid token with a
    // permanent 401. The lock deadline (10 s) outlasts the fetch's own
    // timeouts (2 s connect, 3 s total); a waiter then finds the attempt just
    // made, and its caller rereads the set that worker wrote.
    $lock = _stattic_lock_acquire($path . '.lock', STATTIC_LOCK_WAIT);
    if ($lock === false) {
        $reason = 'jwks_fetch_failed';
        return null;
    }
    try {
        $now = time();
        $current = _stattic_runtime_platform_jwks_record($path);
        if ($current === false) {
            // Never overwrite a set this box can't read: it may be the last good one.
            $reason = 'jwks_fetch_failed';
            $held = false;
            return null;
        }
        $current = is_array($current) ? $current : [];
        if ($now - (int) ($current['attempted_at'] ?? 0) < STATTIC_PLATFORM_JWKS_RETRY_FLOOR_SECONDS) {
            // Inside the floor the last read stands. It answers what it found:
            // the keys it wrote, or its own failure reason (an attempt with no
            // outcome is retryable, never proof a key is gone), never a
            // refusal it didn't make.
            $reason = _stattic_runtime_platform_jwks_failure($current) ?? $reason;
            if (_stattic_runtime_jwks_usable($current['jwks'] ?? null) && $reason === null) {
                return $current['jwks'];
            }
            $held = $current === [] ? null : $current;
            return null;
        }
        _stattic_runtime_write_json_atomic($path, [...$current, 'attempted_at' => $now]);
        $fetched = _stattic_runtime_fetch_platform_jwks($reason);
        // The outcome stays beside the attempt, so a request waiting on this
        // read, or retrying inside the floor, answers what the read found.
        $outcome = $fetched === null
            ? [...$current, 'attempted_at' => $now, 'failed_reason' => (string) ($reason ?? 'jwks_fetch_failed')]
            : ['fetched_at' => $now, 'attempted_at' => $now, 'jwks' => $fetched];
        _stattic_runtime_write_json_atomic($path, $outcome);
        if ($fetched === null) {
            $held = $outcome;
        }
        return $fetched;
    } finally {
        _stattic_lock_release($lock);
    }
}

/**
 * The keys a token with `$kid` may be signed by: the local candidates the
 * fetched set still publishes, plus the fetched set's own. Before the first
 * fetch, the local candidates alone.
 *
 * @param list<array> $local keys in `$xField`/`kid` form
 * @param list<array>|null $platform
 * @return list<array>
 */
function _stattic_runtime_trusted_keys(array $local, ?array $platform, string $kid, string $xField = 'x'): array
{
    if ($platform === null) {
        return $local;
    }
    $published = [];
    foreach ($platform as $key) {
        if (is_array($key) && is_string($key['kid'] ?? null) && is_string($key['x'] ?? null)) {
            $published[$key['kid'] . "\0" . $key['x']] = true;
        }
    }
    $trusted = [];
    foreach ($local as $key) {
        $id = (string) ($key['kid'] ?? '') . "\0" . (string) ($key[$xField] ?? '');
        if (isset($published[$id])) {
            $trusted[$id] = $key;
        }
    }
    foreach (_stattic_runtime_jwks_for_kid($platform, $kid) as $key) {
        $id = (string) ($key['kid'] ?? '') . "\0" . (string) ($key['x'] ?? '');
        $trusted[$id] ??= $xField === 'x'
            ? $key
            : ['kid' => (string) ($key['kid'] ?? ''), 'alg' => 'EdDSA', $xField => (string) ($key['x'] ?? '')];
    }
    return array_values($trusted);
}

/** @return list<array> the Ed25519 keys in `$keys` a token with this kid may be signed by. */
function _stattic_runtime_jwks_for_kid(array $keys, string $kid): array
{
    $candidates = [];
    foreach ($keys as $key) {
        if (is_array($key) && ($key['kty'] ?? null) === 'OKP' && ($key['crv'] ?? null) === 'Ed25519' && ($kid === '' || ($key['kid'] ?? null) === $kid)) {
            $candidates[] = $key;
        }
    }
    return $candidates;
}

// Usable = at least one Ed25519 OKP signing key with a public component. The
// local-file and base64 lanes are operator-provided and keep their looser
// is_array(keys) check; this gate is for the untrusted network doc.
function _stattic_runtime_jwks_usable(mixed $jwks): bool
{
    if (!is_array($jwks) || !is_array($jwks['keys'] ?? null) || $jwks['keys'] === []) {
        return false;
    }
    return array_any($jwks['keys'], static fn (mixed $key): bool =>
        is_array($key)
        && ($key['kty'] ?? null) === 'OKP'
        && ($key['crv'] ?? null) === 'Ed25519'
        && is_string($key['x'] ?? null)
        && strlen(_stattic_base64url_decode($key['x'])) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
}

/**
 * @return list<array> every Ed25519 key for this kid; a kid-less token matches
 *         them all, and the caller stops at the first that verifies. Local
 *         anchors first, then the fetched platform set
 *         (_stattic_runtime_platform_jwks), refreshed on an unknown kid only
 *         where the lane may fetch.
 */
function _stattic_runtime_signing_jwks(string $privateRoot, string $kid, bool $allowFetch, ?string &$reason = null, bool $readOnly = false): array
{
    // The fetched set first, read-only: a kid it already holds needs no read
    // of the bootstrap source either, so nothing below waits for one.
    // Management, upload and editor lanes are strict about an unreadable set
    // (a management read included); a serving lane never fetches, and its
    // local keys decide, as before the first fetch.
    $strict = $allowFetch || $readOnly;
    // Only a lane that may fetch needs it: it decides whether the bootstrap
    // read may fetch. A lane that never fetches reads the set once, below.
    $published = $allowFetch ? _stattic_runtime_platform_jwks($privateRoot, 'none', strict: $strict) : null;
    $inPublished = $published !== null && _stattic_runtime_jwks_for_kid($published, $kid) !== [];
    $localReason = null;
    $jwks = _stattic_runtime_jwks($privateRoot, $allowFetch && !$inPublished, $localReason, $readOnly);
    $local = _stattic_runtime_jwks_for_kid(is_array($jwks['keys'] ?? null) ? $jwks['keys'] : [], $kid);
    $platformReason = null;
    // A kid is unknown only if neither the local anchors nor the fetched set
    // has it: a key the published set already holds needs no read.
    $known = $local !== [] || $inPublished;
    $platform = _stattic_runtime_platform_jwks(
        $privateRoot,
        !$allowFetch || $readOnly ? 'none' : (!$known && $kid !== '' ? 'unknown_kid' : 'stale'),
        $platformReason,
        strict: $strict,
    );
    $candidates = _stattic_runtime_trusted_keys($local, $platform, $kid);
    // `$platformReason` comes from the same read as `$platform`: when the
    // published set lacks the key but that read did not succeed, nothing
    // proves the key is gone, so the answer is that read's failure, retryable.
    // A published set its latest read fetched successfully decides alone: a
    // key it lacks is missing, whatever an earlier bootstrap attempt saw.
    if ($candidates === []) {
        $reason ??= _stattic_runtime_signing_key_verdict($platform, $platformReason, $local, $localReason);
    }
    return $candidates;
}

/**
 * Why no key verifies a token: the published-set read's failure when it did
 * not succeed (retryable, never proof a key is gone); `key_missing` when a set
 * its latest read fetched successfully lacks the key, whatever an earlier
 * bootstrap attempt saw; else the bootstrap read's reason when the box has no
 * local key for it; else `key_missing`.
 *
 * @param list<array>|null $platform
 * @param list<array> $local
 */
function _stattic_runtime_signing_key_verdict(?array $platform, ?string $platformReason, array $local, ?string $localReason): string
{
    return match (true) {
        in_array($platformReason, ['jwks_fetch_failed', 'api_base_url_missing'], true) => $platformReason,
        $platform !== null && $platformReason === null => 'key_missing',
        $local === [] => $localReason ?? $platformReason ?? 'key_missing',
        default => 'key_missing',
    };
}

// The ONE control-plane-token verifier, for every aud. It returns claims or
// null and never writes a response, so the serving lane leaks nothing about
// which spaces, versions and digests exist. The admin lane maps `$rejection`
// through its own vocabulary (admin/auth.php).
//
// `$profile` is the lane's data: `claims` (ordered claim => ['equals' => …] |
// ['present' => true]), `scope_valid`, `state_valid`, `allow_jwks_fetch`,
// `instance_pinned`.
//
// Check order is load-bearing. `scope_valid` runs before the runtime pin so an
// invalid public request never reaches mounted storage, and `state_valid`
// before the key lookup so a bad token costs zero lookups. Both compare only
// caller-supplied values against the token's own, so neither is an oracle. The
// `claims` profile runs LAST, after the signature: pinning a claim means
// nothing until the token is proven authentic.
function _stattic_runtime_token_claims(
    string $privateRoot,
    string $token,
    string $aud,
    array $profile = [],
    ?array &$rejection = null
): ?array {
    $reject = static function (string $reason, string $claim = '', string $rule = '') use (&$rejection): ?array {
        $rejection = ['reason' => $reason, 'claim' => $claim, 'rule' => $rule];
        return null;
    };
    if ($token === '') {
        return $reject('token_missing');
    }
    $parsed = _stattic_jwt_parse($token);
    if ($parsed === null || ($parsed['header']['alg'] ?? null) !== 'EdDSA') {
        return $reject('malformed');
    }
    $claims = $parsed['claims'];
    if (($claims['aud'] ?? null) !== $aud) {
        return $reject('audience');
    }
    $scopeValid = $profile['scope_valid'] ?? null;
    if (is_callable($scopeValid) && $scopeValid($claims) !== true) {
        return $reject('scope');
    }

    // Pinned to this runtime so a token lifted from one origin cannot be replayed
    // against another; a space move re-runs finalize and re-mints. Opting out is
    // for a lane whose token names its own Space and resolves nothing outside it
    // (the blob gate): it is already usable only on the host holding that Space,
    // and the minter has no placement to pin at mint time.
    $runtimeInstanceId = _stattic_runtime_instance_id();
    if (
        ($profile['instance_pinned'] ?? true) === true
        && (
            $runtimeInstanceId === ''
            || !is_string($claims['runtime_instance_id'] ?? null)
            || !hash_equals($runtimeInstanceId, (string) $claims['runtime_instance_id'])
        )
    ) {
        return $reject('instance');
    }

    // `exp` is a backstop (the scope claims are the boundary) but stays required
    // so an unbounded token cannot be minted by omission.
    $now = time();
    if (!isset($claims['exp']) || (int) $claims['exp'] < $now) {
        return $reject('expired');
    }
    if (isset($claims['nbf']) && (int) $claims['nbf'] > $now + 30) {
        return $reject('expired');
    }
    $stateValid = $profile['state_valid'] ?? null;
    if (is_callable($stateValid) && $stateValid($claims) !== true) {
        return $reject('state');
    }

    $keyReason = null;
    $jwks = _stattic_runtime_signing_jwks(
        $privateRoot,
        is_string($parsed['header']['kid'] ?? null) ? $parsed['header']['kid'] : '',
        ($profile['allow_jwks_fetch'] ?? false) === true,
        $keyReason,
        ($profile['read_only'] ?? false) === true,
    );
    if ($jwks === []) {
        return $reject((string) $keyReason);
    }
    $signatureValid = false;
    foreach ($jwks as $jwk) {
        $publicKey = _stattic_base64url_decode((string) ($jwk['x'] ?? ''));
        if (_stattic_jwt_ed25519_valid($parsed['signing_input'], $parsed['signature'], $publicKey)) {
            $signatureValid = true;
            break;
        }
    }
    if (!$signatureValid) {
        return $reject('signature');
    }

    foreach (is_array($profile['claims'] ?? null) ? $profile['claims'] : [] as $claim => $rule) {
        $value = $claims[$claim] ?? null;
        if (($rule['present'] ?? false) === true) {
            if (!is_string($value) || trim($value) === '') {
                return $reject('claim', (string) $claim, 'present');
            }
            continue;
        }
        $expected = (string) ($rule['equals'] ?? '');
        if (!is_string($value) || !hash_equals($expected, $value)) {
            return $reject('claim', (string) $claim, 'equals');
        }
    }

    return $claims;
}

// The blob token gate's audience entry (contracts §7).
//
// Claim schema, minted by the control plane with EdDSA. `aud`, `space_id` and
// `exp` are always required; the rest select EXACTLY ONE of four resolvers:
//
//   record lane   record + sha256          an uploads-store object; the record's
//                                          own sha must equal the claim's
//   upload lane   upload + sha256          a blob an OPEN publish session has
//                                          accepted, for a version whose catalog
//                                          does not exist yet
//   sha lane      version_id + sha256      a blob the version's manifest lists,
//                 [+ route_name]           optionally that of a variant channel
//   path lane     version_id + path + view a path the version's CATALOG carries
//                                          in `source` or `served`
//
//   exp        control-plane TTLs: download 10 min, scan 60 min
//
// The path lane carries no `route_name`: per-channel bytes are
// content-addressed, the scanner enumerates a channel and fetches by sha, and
// no customer-facing read names a channel.
//
// Returns the claims or null; every rejection is the caller's uniform 404.
function _stattic_runtime_blob_gate_claims(string $privateRoot, string $token): ?array
{
    $claims = _stattic_runtime_token_claims($privateRoot, $token, 'spacefast-blob-gate', [
        // Its own Space is the entire scope, so there is nothing to pin a
        // placement against; see _stattic_runtime_token_claims.
        'instance_pinned' => false,
        // The serving lane never waits on an outbound JWKS fetch.
        'allow_jwks_fetch' => false,
        'scope_valid' => static function (array $claims): bool {
            $nonEmpty = static fn (mixed $value): bool => is_string($value) && $value !== '';
            if (!$nonEmpty($claims['space_id'] ?? null)) {
                return false;
            }
            $record = $claims['record'] ?? null;
            $upload = $claims['upload'] ?? null;
            $versionId = $claims['version_id'] ?? null;
            $path = $claims['path'] ?? null;
            $hasSha = $nonEmpty($claims['sha256'] ?? null)
                && _stattic_is_sha256_hex(strtolower((string) $claims['sha256']));
            // Exactly one resolver: two would let a deleted record be laundered
            // through a version, or a path claim borrow a sha claim's answer.
            $lanes = (int) $nonEmpty($record) + (int) $nonEmpty($upload) + (int) $nonEmpty($path);
            if ($lanes > 1) {
                return false;
            }
            if ($nonEmpty($record) || $nonEmpty($upload)) {
                // A record resolves in the uploads store and an upload id in the
                // open publish session; a version scope, a channel or a view on
                // either would name something neither can answer.
                return $hasSha
                    && $versionId === null
                    && !array_key_exists('route_name', $claims)
                    && !array_key_exists('view', $claims);
            }
            if (!$nonEmpty($versionId)) {
                return false;
            }
            if ($nonEmpty($path)) {
                // The gate never receives a filesystem path: `path` is a version
                // path, normalized and looked up by the shared resolver.
                return !$hasSha
                    && !array_key_exists('sha256', $claims)
                    && !array_key_exists('route_name', $claims)
                    && in_array($claims['view'] ?? null, STATTIC_RUNTIME_VERSION_FILE_VIEWS, true);
            }
            $routeName = $claims['route_name'] ?? null;
            if ($routeName !== null && (!$nonEmpty($routeName) || strlen($routeName) > 128)) {
                return false;
            }
            return $hasSha && !array_key_exists('view', $claims);
        },
    ]);
    return is_array($claims) ? $claims : null;
}

// Only pure outcomes may be memoized: time-dependent and stateful checks
// (exp/nbf, aud, jti consumption) stay outside in _stattic_visitor_verify.
// Never cross-request: a signature verdict must not outlive its request, and
// per-space key material must not land in pool-shared storage.

const STATTIC_JWT_VERIFY_MEMO_MAX = 256;

function &_stattic_jwt_verify_memo(): array
{
    static $memo = [];
    return $memo;
}

function _stattic_jwt_verify_memo_reserve(array &$memo): void
{
    if (count($memo) >= STATTIC_JWT_VERIFY_MEMO_MAX) {
        $memo = [];
    }
}

function _stattic_jwt_parse_memo(string $token): ?array
{
    $memo = &_stattic_jwt_verify_memo();
    $key = 'parse:' . hash('sha256', $token);
    if (!array_key_exists($key, $memo)) {
        _stattic_jwt_verify_memo_reserve($memo);
        $memo[$key] = _stattic_jwt_parse($token);
    }
    return $memo[$key];
}

// `$keyFingerprint` is part of the memo key so a rotation mid-request forces a
// fresh verification.
function _stattic_jwt_signature_valid_memo(string $keyFingerprint, string $token, callable $verify): bool
{
    $memo = &_stattic_jwt_verify_memo();
    $key = 'sig:' . hash('sha256', $keyFingerprint . "\0" . $token);
    if (!array_key_exists($key, $memo)) {
        _stattic_jwt_verify_memo_reserve($memo);
        $memo[$key] = $verify() === true;
    }
    return $memo[$key] === true;
}

// Every issuer a token with this kid could have been signed by. A kid-less token
// (or issuer) matches every key, so a rotation cannot sign a visitor out.
function _stattic_jwt_issuers_for_kid(array $issuers, string $kid): array
{
    $candidates = [];
    foreach ($issuers as $issuer) {
        if (!is_array($issuer) || ($issuer['alg'] ?? 'EdDSA') !== 'EdDSA') {
            continue;
        }
        $issuerKid = is_string($issuer['kid'] ?? null) ? $issuer['kid'] : '';
        if ($kid === '' || $issuerKid === '' || $issuerKid === $kid) {
            $candidates[] = $issuer;
        }
    }
    return $candidates;
}

function _stattic_jwt_issuer_fingerprint(array $issuer): string
{
    return hash('sha256', json_encode([
        'alg' => is_string($issuer['alg'] ?? null) ? (string) $issuer['alg'] : 'EdDSA',
        'kid' => is_string($issuer['kid'] ?? null) ? (string) $issuer['kid'] : '',
        'publicKey' => is_string($issuer['publicKey'] ?? null) ? (string) $issuer['publicKey'] : '',
    ], JSON_UNESCAPED_SLASHES));
}

// How far ahead of this box's clock a visitor token may start. Covers clock
// skew between the minting control plane and the box, nothing more.
const STATTIC_VISITOR_JWT_START_SKEW_SECONDS = 30;

function _stattic_visitor_verify(string $token, array $options): ?array
{
    $parsed = _stattic_jwt_parse_memo($token);
    if ($parsed === null) {
        return null;
    }
    $header = $parsed['header'];
    $claims = $parsed['claims'];
    $alg = $header['alg'] ?? null;
    $kid = is_string($header['kid'] ?? null) ? $header['kid'] : '';

    $now = is_int($options['now'] ?? null) ? $options['now'] : time();
    if (array_key_exists('authorityExpiresAt', $claims)
        && (!is_int($claims['authorityExpiresAt']) || $claims['authorityExpiresAt'] <= $now)) {
        return null;
    }
    // Expired means expired. Skew between the control plane and a box only
    // delays a token's start, so `nbf` keeps a short allowance and `exp` none:
    // every lifetime here is the mint's own, and a 60 s handoff must not
    // admit for six minutes.
    $claimExp = isset($claims['exp']) ? (int) $claims['exp'] : null;
    if ($claimExp === null || $claimExp <= $now) {
        return null;
    }
    if (isset($claims['nbf']) && (int) $claims['nbf'] > $now + STATTIC_VISITOR_JWT_START_SKEW_SECONDS) {
        return null;
    }
    // The audience names the Space, so a handoff keeps its identity across
    // claim, rename and custom domains. The mint also records the serving host
    // in its own claim, which must equal the host this request arrived on, so a
    // token lifted from one origin is refused on every other.
    $host = _stattic_normalize_hostname((string) ($options['host'] ?? ''));
    $expectedSpaceId = is_string($options['spaceId'] ?? null) ? $options['spaceId'] : '';
    $audience = is_string($claims['aud'] ?? null) ? $claims['aud'] : '';
    if ($host === '' || $audience === '' || $expectedSpaceId === '') {
        return null;
    }
    if (!hash_equals($expectedSpaceId, $audience)) {
        return null;
    }
    $hostClaim = is_string($claims['host'] ?? null) ? _stattic_normalize_hostname($claims['host']) : '';
    if ($hostClaim === '' || !hash_equals($host, $hostClaim)) {
        return null;
    }
    $expectedIssuer = is_string($options['issuer'] ?? null) ? $options['issuer'] : '';
    if (
        $expectedIssuer === ''
        || !is_string($claims['iss'] ?? null)
        || !hash_equals($expectedIssuer, $claims['iss'])
    ) {
        return null;
    }
    // `generation` pins a token to the access generation this engine serves:
    // present, the claim must equal it; null, the lane does not depend on it
    // (platform system-view tokens, see _stattic_access_verify_system_view_token).
    if (array_key_exists('generation', $options) && $options['generation'] !== null) {
        $generation = (int) $options['generation'];
        $tokenGeneration = isset($claims['generation']) ? (int) $claims['generation'] : -1;
        if ($tokenGeneration !== $generation) {
            return null;
        }
    }
    // `spaceIdClaim => false`: a token bound to the Space only through `aud`
    // (checked above), like the Terms acceptance. Every other lane also needs
    // the explicit claim.
    $spaceId = is_string($options['spaceId'] ?? null) ? $options['spaceId'] : '';
    if (
        $spaceId === ''
        || (($options['spaceIdClaim'] ?? true) !== false
            && (!is_string($claims['spaceId'] ?? null) || !hash_equals($spaceId, $claims['spaceId'])))
    ) {
        return null;
    }

    if ($alg !== 'EdDSA') {
        return null;
    }
    $issuers = is_array($options['issuers'] ?? null) ? $options['issuers'] : [];
    $candidates = _stattic_jwt_issuers_for_kid($issuers, $kid);
    // The route's `visitor_jwks` is the copy the control plane last wrote; the
    // fetched platform set decides which of its keys still verify and adds one
    // rotated in since. Read only: a visitor never waits on a key fetch.
    $candidates = _stattic_runtime_trusted_keys(
        $candidates,
        _stattic_runtime_platform_jwks(is_string($options['privateRoot'] ?? null) ? $options['privateRoot'] : ''),
        $kid,
        'publicKey',
    );
    if ($candidates === []) {
        return null;
    }
    $signatureValid = false;
    foreach ($candidates as $issuer) {
        $issuerFingerprint = _stattic_jwt_issuer_fingerprint($issuer);
        $publicKey = _stattic_base64url_decode((string) ($issuer['publicKey'] ?? ''));
        if (_stattic_jwt_signature_valid_memo(
            $issuerFingerprint,
            $token,
            static fn (): bool => _stattic_jwt_ed25519_valid($parsed['signing_input'], $parsed['signature'], $publicKey),
        )) {
            $signatureValid = true;
            break;
        }
    }
    if (!$signatureValid) {
        return null;
    }
    if (!empty($options['requireJti'])) {
        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || trim($jti) === '') {
            return null;
        }
        $iat = isset($claims['iat']) ? (int) $claims['iat'] : null;
        $iatMaxAge = (int) ($options['iatMaxAge'] ?? 300);
        if ($iat === null || $iat < $now - $iatMaxAge || $iat > $now + STATTIC_VISITOR_JWT_START_SKEW_SECONDS) {
            return null;
        }
        $privateRoot = is_string($options['privateRoot'] ?? null) ? $options['privateRoot'] : '';
        if ($privateRoot === '') {
            return null;
        }
        // Fail closed: a replayed OR unstorable jti both reject. No access is
        // handed out when the replay guard cannot record the id.
        if (_stattic_jwt_consume_jti($privateRoot, 'visitor', $jti, $claimExp, $now) !== 'ok') {
            return null;
        }
    }

    return [
        'sub' => is_string($claims['sub'] ?? null) ? $claims['sub'] : '',
        'exp' => $claimExp,
        'claims' => $claims,
    ];
}

// Replay markers expire at the token's own exp, stamped as the marker's mtime.
// The sweep is throttled: unthrottled it runs inside every token consume, which
// is quadratic across a deploy burst. Markers also reclaim lazily on collision,
// so the cadence bounds disk usage only, never correctness.
function _stattic_jwt_replay_store(string $privateRoot): array
{
    $root = $privateRoot . '/runtime/jti';
    return _stattic_record_store($root, [
        'retention' => [
            'mtime_seconds' => 0,
            'field' => 'exp',
            'throttle_seconds' => 300,
            'marker' => $root . '/.last-cleanup',
        ],
    ]);
}

// Keep native paths and token identifiers out of the platform diagnostic. The
// diagnostic also rides on the 503, distinguishing a full disk and a
// read-only filesystem from other storage faults.
function _stattic_jwt_replay_storage_failure(string $phase, ?array $error): array
{
    $message = (string) ($error['message'] ?? '');
    $operation = 'unknown';
    foreach (['mkdir', 'fopen', 'fwrite', 'fclose', 'unlink'] as $candidate) {
        if (str_starts_with($message, $candidate . '(')) {
            $operation = $candidate;
            break;
        }
    }
    $reason = 'unknown';
    foreach ([
        'File exists', 'No such file or directory', 'Permission denied',
        'No space left on device', 'Disk quota exceeded', 'Read-only file system',
        'Too many open files', 'Input/output error', 'File too large',
    ] as $candidate) {
        if (str_ends_with($message, $candidate)) {
            $reason = $candidate;
            break;
        }
    }
    $failure = ['phase' => $phase, 'operation' => $operation, 'reason' => $reason];
    if ($reason === 'Read-only file system') {
        $failure['storage_state'] = 'read_only_filesystem';
    }
    error_log('spacefast runtime replay_guard_unavailable ' . json_encode($failure, JSON_UNESCAPED_SLASHES) . _stattic_runtime_management_log_suffix());
    return $failure;
}

/**
 * Whether a live replay marker already holds this token id: 'spent', 'unspent',
 * or 'unavailable' when a marker exists but can't be read or carries no
 * integer expiry (never read as unspent, or a spent token would pass the
 * check). Writes nothing.
 */
function _stattic_jwt_jti_spent(string $privateRoot, string $namespace, string $jti, int $now): string
{
    $store = _stattic_jwt_replay_store($privateRoot);
    $read = _stattic_record_store_read($store, hash('sha256', $namespace . ':' . $jti));
    if ($read['state'] === 'unavailable') {
        return 'unavailable';
    }
    if ($read['record'] === null) {
        return 'unspent';
    }
    if (!is_int($read['record']['exp'] ?? null)) {
        return 'unavailable';
    }
    return $read['record']['exp'] >= $now ? 'spent' : 'unspent';
}

// Returns 'ok' (first to claim), 'replayed' (live marker exists),
// 'storage_full' (the disk or quota refused the marker), or 'unavailable' (any
// other failed write with no marker on disk). A replay verdict requires
// evidence: reporting a storage outage as a replay would turn a full disk into
// a permanent-looking auth failure, so callers answer retryable.
// `$namespace` keeps the visitor and management id spaces from colliding.
// `$failure` receives the classified storage fault on 'storage_full' and
// 'unavailable'.
function _stattic_jwt_consume_jti(string $privateRoot, string $namespace, string $jti, int $exp, int $now, ?array &$failure = null): string
{
    $failure = null;
    // Soft mkdir, NOT _stattic_runtime_mkdir: that helper hard-fails 500, which
    // would hide a storage outage behind a generic runtime error.
    error_clear_last();
    if (!_stattic_runtime_mkdir_soft($privateRoot . '/runtime/jti')) {
        $failure = _stattic_jwt_replay_storage_failure('directory', error_get_last());
        return _stattic_jwt_replay_storage_verdict($failure['reason']);
    }
    $store = _stattic_jwt_replay_store($privateRoot);
    _stattic_defer(static function () use ($store, $now): void {
        _stattic_record_store_sweep($store, $now);
    }, beforeTenant: true);

    $id = hash('sha256', $namespace . ':' . $jti);
    $record = ['ns' => $namespace, 'jti' => $jti, 'exp' => $exp];
    error_clear_last();
    if (_stattic_record_store_claim($store, $id, $record, $exp)) {
        return 'ok';
    }
    $claimError = error_get_last();

    $path = _stattic_record_store_path($store, $id);
    $mtime = filemtime($path);
    if ($mtime === false || $mtime < $now) {
        $existing = _stattic_record_store_get($store, $id);
        if ($existing !== null && isset($existing['exp']) && (int) $existing['exp'] < $now) {
            _stattic_record_store_delete($store, $id);
            error_clear_last();
            if (_stattic_record_store_claim($store, $id, $record, $exp)) {
                return 'ok';
            }
            $claimError = error_get_last();
        }
    }

    if (!file_exists($path)) {
        $failure = _stattic_jwt_replay_storage_failure('claim', $claimError);
        return _stattic_jwt_replay_storage_verdict($failure['reason']);
    }
    return 'replayed';
}

function _stattic_jwt_replay_storage_verdict(string $reason): string
{
    return in_array($reason, ['No space left on device', 'Disk quota exceeded'], true)
        ? 'storage_full'
        : 'unavailable';
}

function _stattic_jwt_reject_replayed_jti(string $privateRoot, string $audience, array $claims, int $now): void
{
    $jti = $claims['jti'] ?? null;
    if (!is_string($jti) || trim($jti) === '') {
        _stattic_problem_response(403, 'runtime_jti_missing', 'Runtime token id is required.');
    }
    $exp = isset($claims['exp']) ? (int) $claims['exp'] : $now;
    $status = _stattic_jwt_consume_jti($privateRoot, $audience, $jti, $exp, $now, $failure);
    // Storage outage, not a replay: retryable, never a permanent auth failure.
    // A full disk gets the same code the finalizer uses, so the alert says so.
    if ($status === 'storage_full') {
        _stattic_problem_response(503, 'runtime_storage_full', "The site's disk is full.", ['details' => $failure]);
    }
    if ($status === 'unavailable') {
        $message = is_array($failure) && ($failure['storage_state'] ?? null) === 'read_only_filesystem'
            ? 'Runtime token replay guard storage is read-only.'
            : 'Runtime token replay guard storage is unavailable.';
        _stattic_problem_response(503, 'runtime_replay_guard_unavailable', $message, ['details' => $failure]);
    }
    if ($status !== 'ok') {
        _stattic_problem_response(403, 'runtime_jti_replayed', 'Runtime token id was already used.');
    }
}
