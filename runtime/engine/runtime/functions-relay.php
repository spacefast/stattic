<?php

/**
 * The callback surface a dispatched worker uses for brokered database access.
 * Authority travels inside the presented token; this endpoint never looks a
 * grant up. Database frames are answered in-process by the engine's own MySQL
 * broker (shared/db-broker.php), which encodes results the way the native
 * executor does. An operation costs neither a process spawn nor a fresh MySQL
 * handshake: the `p:` link outlives the request in PHP's own persistent pool,
 * the only lifetime this host allows. Service frames
 * still run the one-shot `service-broker` executor, whose cost is its outbound
 * HTTPS call and whose identity is per invocation. Every call re-enters this
 * space's PHP-FPM pool while the proxied request still occupies a worker in it,
 * the deadlock hazard the broker's one-operation lifetime bounds.
 */

require_once __DIR__ . '/../shared/context.php';
require_once __DIR__ . '/../shared/response.php';
// Config reads answer empty until this has run, which for a credential check
// means silently refusing valid tokens.
require_once __DIR__ . '/../shared/bootstrap-config.php';
require_once __DIR__ . '/../shared/jwt.php';
require_once __DIR__ . '/../shared/runtime-log.php';
require_once __DIR__ . '/../shared/artifacts.php';
require_once __DIR__ . '/../shared/db-broker.php';
require_once __DIR__ . '/../shared/native-process.php';
require_once __DIR__ . '/../shared/functions-wire.generated.php';

// The lanes this relay route serves, keyed by the broker the outbound gateway
// named. The gateway sets that header outside the isolate, so tenant code
// cannot choose its own lane by forging one. Each lane's capabilities are the
// shared broker table's. A lane that runs a native subprocess also names its
// `executor`, the env var its grant travels in, and whether it is handed the
// caller's service identity; the database lane names none of the three,
// because the engine answers its frames itself.
const SPACEFAST_FUNCTIONS_RELAY_BROKERS = [
    'database' => [
        'capabilities' => SPACEFAST_FUNCTIONS_BROKERS['database'],
    ],
    'spacepress' => [
        'capabilities' => SPACEFAST_FUNCTIONS_BROKERS['spacepress'] ?? ['spacepress.call', 'zero.call'],
    ],
    'zero' => ['capabilities' => SPACEFAST_FUNCTIONS_BROKERS['zero']],
    'services' => [
        'executor' => 'service-broker',
        'capabilities' => SPACEFAST_FUNCTIONS_BROKERS['services'],
        'grant_env' => SPACEFAST_FUNCTIONS_SERVICE_BROKER_GRANT_ENV,
        'identity' => true,
    ],
    'assets' => ['capabilities' => SPACEFAST_FUNCTIONS_BROKERS['assets']],
];

// Request headers a SpacePress relay call (`env.SPACEPRESS` / `env.APP`) may forward.
const STATTIC_FUNCTIONS_SPACEPRESS_REQUEST_HEADERS = [
    'accept', 'accept-language', 'content-type', 'cookie',
    'idempotency-key', 'x-wp-nonce', 'x-identity-csrf',
];

// Request headers an assets-binding read may carry: the ones that choose a
// representation of a file, plus the visitor's cookie so a private Space
// answers exactly as it would answer that visitor. Mirrors
// ASSETS_FORWARDED_HEADERS in packages/functions-host/src/assets-binding.ts.
const STATTIC_FUNCTIONS_ASSETS_REQUEST_HEADERS = [
    'accept', 'accept-language', 'cookie', 'if-match', 'if-modified-since',
    'if-none-match', 'if-range', 'if-unmodified-since', 'range',
];

// Operations over the executor's 64 KiB limit still transit so the caller gets
// the named in-band refusal instead of an opaque 413.
const STATTIC_FUNCTIONS_RELAY_MAX_BODY_BYTES = 1048576;

// The dispatch proxy gives a worker 30s; a database call that outlives its
// worker has no caller left to answer.
const STATTIC_FUNCTIONS_RELAY_EXECUTOR_TIMEOUT_MS = 30000;
// Above the executor's own 10 MiB result cap plus envelope; hitting this means
// the child is broken, not the query.
const STATTIC_FUNCTIONS_RELAY_EXECUTOR_STDOUT_MAX_BYTES = 16777216;
const STATTIC_FUNCTIONS_RELAY_EXECUTOR_STDERR_MAX_BYTES = 65536;

const STATTIC_FUNCTIONS_LOG_MAX_BODY_BYTES = 262144; // 256 KiB per delivery

// Deliberately silent about why it refused: distinguishing "wrong signature"
// from "wrong version" would confirm which versions exist.
function _stattic_functions_relay_claims(
    string $privateRoot,
    string $spaceId,
    string $token,
    array $serving
): ?array {
    return _stattic_runtime_token_claims($privateRoot, $token, SPACEFAST_FUNCTIONS_TOKEN_AUDIENCES['relay'], [
        'scope_valid' => static function (array $claims) use ($spaceId): bool {
            if (!is_string($claims['space_id'] ?? null) || !hash_equals($spaceId, (string) $claims['space_id'])) {
                return false;
            }
            $versionId = is_string($claims['version_id'] ?? null) ? (string) $claims['version_id'] : '';
            return $versionId !== '' && preg_match('/^[A-Za-z0-9_-]{1,128}$/', $versionId) === 1;
        },
        // Retained versions keep their capabilities only within the current authorization generation.
        'state_valid' => static fn (array $claims): bool =>
            _stattic_functions_relay_ownership_valid($claims, $serving)
            && is_dir(_stattic_version_root($privateRoot, $spaceId, (string) $claims['version_id'])),
    ]);
}

// A credential minted before ownership binding carries no revision. It stays
// valid until a refresh re-mints it, but only if it was signed no earlier than
// the Space's last ownership change; a transfer always projects a new revision.
// Without a projected revision there is nothing to judge it against.
function _stattic_functions_relay_ownership_valid(array $claims, array $serving): bool
{
    if (array_key_exists('ownership_revision', $claims)) {
        return array_key_exists('ownership_revision', $serving)
            && $claims['ownership_revision'] === $serving['ownership_revision'];
    }
    $revision = $serving['ownership_revision'] ?? null;
    if (!is_string($revision) || !is_int($claims['iat'] ?? null)) {
        return false;
    }
    try {
        $changedAt = (new DateTimeImmutable($revision))->getTimestamp();
    } catch (Exception) {
        return false;
    }
    return $claims['iat'] >= $changedAt;
}
// Fail closed: an absent or malformed claim yields an empty grant.
function _stattic_functions_relay_grant(array $claims, array $allowed): array
{
    $granted = [];
    foreach (is_array($claims['capabilities'] ?? null) ? $claims['capabilities'] : [] as $capability) {
        if (is_string($capability) && in_array($capability, $allowed, true)) {
            $granted[] = $capability;
        }
    }
    return $granted;
}

function _stattic_functions_relay_bearer(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (!is_string($header) || !str_starts_with($header, 'Bearer ')) {
        return '';
    }
    return trim(substr($header, 7));
}

/**
 * The executor's environment is built fresh, never inherited: the labeled
 * database URL, the grant, and the configured result limits are the only
 * things the child may see.
 *
 * The grant names services; an ungranted service is refused inside the broker
 * as well as here.
 */
function _stattic_functions_relay_executor_env(array $claims, string $broker, array $grant, array $config = [], ?array $visitor = null): array
{
    $definition = SPACEFAST_FUNCTIONS_RELAY_BROKERS[$broker];
    $env = _stattic_zero_runner_base_env();
    foreach (['SPACEFAST_ZERO_DB_ROWS_MAX', 'SPACEFAST_ZERO_DB_RESULT_BYTES_MAX'] as $name) {
        $value = (string) _stattic_config_value($name);
        if ($value !== '') {
            $env[$name] = $value;
        }
    }
    $env[$definition['grant_env']] = implode(',', $grant);
    if ($definition['identity']) {
        $env += _stattic_service_broker_env([
            'spaceId' => is_string($claims['space_id'] ?? null) ? $claims['space_id'] : '',
            'versionId' => is_string($claims['version_id'] ?? null) ? $claims['version_id'] : '',
            'invocationId' => _stattic_functions_relay_invocation_id(),
            'visitor' => $visitor,
        ], $config);
    }
    return $env;
}

/**
 * The invocation this frame belongs to, as the origin named it when it
 * dispatched. An absent header yields an empty identity.
 */
function _stattic_functions_relay_invocation_id(): string
{
    return _stattic_service_invocation_id($_SERVER[SPACEFAST_FUNCTIONS_RELAY_SERVER_VARS['invocation']] ?? '');
}

/**
 * The broker the gateway selected, restricted to the ones this relay runs.
 * Absent means the database broker: a dispatch from an older host names none.
 */
function _stattic_functions_relay_broker(): ?string
{
    $raw = $_SERVER[SPACEFAST_FUNCTIONS_RELAY_SERVER_VARS['broker']] ?? '';
    if (!is_string($raw) || $raw === '') {
        return 'database';
    }
    return array_key_exists($raw, SPACEFAST_FUNCTIONS_RELAY_BROKERS) ? $raw : null;
}

// Never returns.
function _stattic_functions_relay_serve(string $privateRoot, string $spaceId, string $requestMethod, array $serving = []): void
{
    if ($requestMethod !== 'POST') {
        _stattic_method_not_allowed('POST', ['code' => 'method_not_allowed', 'message' => 'Relay accepts POST.']);
    }
    $claims = _stattic_functions_relay_claims($privateRoot, $spaceId, _stattic_functions_relay_bearer(), $serving);
    if ($claims === null) {
        _stattic_problem_refused(401, 'relay_unauthorized', 'Relay credential is not valid.');
    }
    $broker = _stattic_functions_relay_broker();
    if ($broker === null) {
        _stattic_problem_refused(403, 'relay_forbidden', 'Relay broker is not recognised.');
    }
    $brokerCapabilities = SPACEFAST_FUNCTIONS_RELAY_BROKERS[$broker]['capabilities'];
    // Narrowed to the selected broker before the grant is checked for
    // emptiness: a version granted only database access must not be able to
    // reach the service executor by naming it, and vice versa.
    $grant = _stattic_functions_relay_grant($claims, $brokerCapabilities);
    if ($grant === []) {
        _stattic_problem_refused(403, 'relay_forbidden', 'Relay credential grants no brokered capability.');
    }
    $body = _stattic_bounded_request_body(STATTIC_FUNCTIONS_RELAY_MAX_BODY_BYTES);
    if ($body === null) {
        _stattic_problem_refused(413, 'relay_payload_too_large', 'Relay frame exceeds the size limit.');
    }

    if ($broker === 'assets') {
        _stattic_functions_assets_serve($privateRoot, $spaceId, $claims, $body);
    }

    if ($broker === 'spacepress') {
        _stattic_functions_spacepress_serve($privateRoot, $spaceId, $claims, $body, $serving);
        return;
    }

    if ($broker === 'database') {
        // The broker is bound to the same URL resolution every other database
        // lane uses, and to exactly the grant this credential carries; the
        // result limits it enforces read the same configuration names directly.
        // The persistent link makes a handler's Kth query cost a round trip,
        // not a spawn and a handshake.
        _stattic_db_broker_bind_provider();
        _stattic_db_broker_grant($grant);
        $versionRoot = _stattic_version_root($privateRoot, $spaceId, $claims['version_id']);
        $functions = _stattic_functions_config_read($versionRoot);
        $databases = $functions['kind'] === 'present' ? ($functions['value']['artifact']['d1'] ?? []) : [];
        $frame = json_decode($body, true);
        $d1Frame = $databases !== [] || (is_array($frame) && array_key_exists('d1', $frame));
        // Preview or live is decided for every frame before dispatch. The raw
        // lane reaches the box's whole database (live D1 tables, their ledgers,
        // WordPress), so only the live version may use it; a preview Worker's
        // `env.DB` reaches its own D1 tables or nothing. An unreadable pointer
        // is no evidence either way, so it refuses rather than guess.
        require_once __DIR__ . '/../shared/preview.php';
        $versionId = (string) $claims['version_id'];
        try {
            $previewScope = _stattic_runtime_version_is_preview($privateRoot, $spaceId, $versionId) ? $versionId : null;
        } catch (RuntimeException $error) {
            if (!$d1Frame) {
                _stattic_problem_refused(503, 'relay_unavailable', 'The live version could not be read.');
            }
            _stattic_response_send(200, json_encode(['ok' => false, 'code' => 'd1_error', 'message' => 'D1_ERROR: database operation failed.'], JSON_THROW_ON_ERROR), 'application/json; charset=utf-8', ['Cache-Control' => 'no-store']);
        }
        if ($d1Frame) {
            require_once __DIR__ . '/../shared/d1-broker.php';
            if ($previewScope !== null && $databases !== []) {
                try {
                    // Migrating is the platform's work, not the Worker's: it
                    // runs directly on the broker connection, outside the
                    // frame's grant and operation budget.
                    _stattic_preview_d1_ensure($privateRoot, $spaceId, $versionId, $databases);
                } catch (RuntimeException|JsonException $error) {
                    $message = str_starts_with($error->getMessage(), 'D1_') ? $error->getMessage() : 'D1_ERROR: database operation failed.';
                    _stattic_response_send(200, json_encode(['ok' => false, 'code' => 'd1_error', 'message' => $message], JSON_THROW_ON_ERROR), 'application/json; charset=utf-8', ['Cache-Control' => 'no-store']);
                }
            }
            $answer = _sf_d1_execute($body, $spaceId, $databases, $previewScope);
        } elseif ($previewScope !== null) {
            _stattic_problem_refused(403, 'relay_forbidden', 'A preview version reaches only its own D1 databases.');
        } else {
            $answer = _stattic_db_broker_execute($body);
        }
        // A frame must never leave an open transaction behind, holding row
        // locks, so the rollback lands before the answer does.
        _stattic_db_broker_rollback_open_transaction();
        _stattic_response_send(200, $answer, 'application/json; charset=utf-8', [
            'Cache-Control' => 'no-store',
        ]);
    }

    require_once __DIR__ . '/identity-context.php';
    $versionRoot = _stattic_version_root($privateRoot, $spaceId, $claims['version_id']);
    $config = [];
    if (is_file($versionRoot . '/zero/config.json')) {
        $zeroConfig = _stattic_runtime_read_json($versionRoot . '/zero/config.json');
        if (is_array($zeroConfig)) {
            $config = $zeroConfig;
        }
    }
    if ($config === []) {
        $functions = _stattic_functions_config_read($versionRoot);
        $config = $functions['kind'] === 'present' ? $functions['value'] : [];
    }
    $config['billing'] = is_array($serving['billing'] ?? null) ? $serving['billing'] : [];
    $config['email'] = is_array($serving['email'] ?? null) ? $serving['email'] : null;
    $serving['space_id'] = $spaceId;
    $serving['version_id'] = $claims['version_id'];
    $visitorHost = $_SERVER[SPACEFAST_FUNCTIONS_RELAY_SERVER_VARS['visitorHost']] ?? null;
    $host = is_string($visitorHost) ? $visitorHost : (string) ($_SERVER['HTTP_HOST'] ?? '');
    // Read only the signed cookie. The Authorization header is the relay grant,
    // not a visitor credential, and must not shadow the cookie.
    $cookieIdentity = _stattic_current_session_identity_uncached(
        $serving, _stattic_normalize_hostname($host), null, _stattic_visitor_cookie_from_request()
    );
    $identity = _stattic_zero_identity_from_principal($cookieIdentity);
    $visitor = $identity === null ? null : ['subject' => $identity['userId']];
    if ($visitor !== null) {
        $proof = _stattic_access_identity_visitor_proof($cookieIdentity);
        if ($proof !== null) {
            $visitor['proof'] = $proof;
        }
    }
    if ($broker === 'zero') {
        require_once __DIR__ . '/../deprecated/legacy-serve.php';
        _stattic_legacy_serve_relay_zero($body, $visitor, $identity, $spaceId, $config, $versionRoot, $serving, $host);
    }

    // A preview Worker's mail is accepted and dropped unless its version opts
    // in, the same rule the preview's WordPress follows (shared/preview.php).
    $serviceFrame = $broker === 'services' ? json_decode($body, true) : null;
    if (
        is_array($serviceFrame)
        && ($serviceFrame['service'] ?? null) === 'email'
        && ($serviceFrame['operation'] ?? null) === 'send'
        && in_array('email.send', $grant, true)
    ) {
        require_once __DIR__ . '/../shared/preview.php';
        $versionId = (string) $claims['version_id'];
        try {
            $preview = _stattic_runtime_version_is_preview($privateRoot, $spaceId, $versionId);
        } catch (RuntimeException) {
            _stattic_problem_refused(503, 'relay_unavailable', 'The Space route could not be read.');
        }
        $variableValues = is_array($config['variableValues'] ?? null) ? $config['variableValues'] : [];
        if ($preview && !_stattic_preview_allows($variableValues, STATTIC_PREVIEW_ALLOW_MAIL)) {
            $GLOBALS['SPACEFAST_PREVIEW_GUARD'] = ['version_id' => $versionId, 'held' => []];
            _stattic_preview_record('mail_held', []);
            _stattic_response_send(200, '{"ok":true,"result":true,"held":"preview"}', 'application/json; charset=utf-8', [
                'Cache-Control' => 'no-store',
            ]);
        }
    }

    $result = _stattic_runtime_run_subprocess(
        [_stattic_runtime_native_binary(), SPACEFAST_FUNCTIONS_RELAY_BROKERS[$broker]['executor']],
        _stattic_functions_relay_executor_env($claims, $broker, $grant, $config, $visitor),
        $body,
        null,
        STATTIC_FUNCTIONS_RELAY_EXECUTOR_TIMEOUT_MS,
        STATTIC_FUNCTIONS_RELAY_EXECUTOR_STDOUT_MAX_BYTES,
        STATTIC_FUNCTIONS_RELAY_EXECUTOR_STDERR_MAX_BYTES
    );
    $stdout = trim($result['stdout']);
    if (!$result['spawned'] || $result['timedOut'] || $result['exitCode'] !== 0 || $stdout === '') {
        _stattic_problem_refused(503, 'relay_unavailable', 'Relay executor is unavailable.');
    }

    _stattic_response_send(200, $stdout, 'application/json; charset=utf-8', [
        'Cache-Control' => 'no-store',
    ]);
}

// Drops every inbound header and credential the relay request carried, so
// neither the relay JWT nor a forged visitor header reaches the lane it boots.
// Only the request-scoped header lists the caller sets next are let back in.
function _stattic_functions_relay_reset_server_headers(): void
{
    $testIncludedFilesProbe = getenv('SPACEFAST_RUNTIME_TEST_MODE') === '1'
        && ($_SERVER['HTTP_X_SPACEFAST_TEST_INCLUDED_FILES'] ?? '') === '1';
    foreach (array_keys($_SERVER) as $name) {
        if (is_string($name) && (str_starts_with($name, 'HTTP_') || str_starts_with($name, 'REDIRECT_HTTP_'))) {
            unset($_SERVER[$name]);
        }
    }
    if ($testIncludedFilesProbe) {
        $_SERVER['HTTP_X_SPACEFAST_TEST_INCLUDED_FILES'] = '1';
    }
    unset($_SERVER['CONTENT_TYPE'], $_SERVER['CONTENT_LENGTH'], $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']);
}

/**
 * A worker's `env.ASSETS.fetch()`: one GET of the version's own static
 * files, answered by the ordinary serve path so headers, ranges, conditional
 * requests and the published not-found handling all behave as they do for a
 * visitor. The relay call's own request is replaced by the one it carries,
 * and serve.php refuses any host that does not resolve to the credential's
 * Space and version, never re-enters the worker, and keeps the answer out of
 * every shared cache. Never returns.
 */
function _stattic_functions_assets_serve(string $privateRoot, string $spaceId, array $claims, string $body): void
{
    $frame = json_decode($body, true);
    $method = is_array($frame) ? ($frame['method'] ?? null) : null;
    $target = is_array($frame) ? ($frame['path'] ?? null) : null;
    $host = is_array($frame) ? ($frame['host'] ?? null) : null;
    $headers = is_array($frame) && is_array($frame['headers'] ?? null) ? $frame['headers'] : [];
    if (
        // GET only: the answer rides this POST's response, which must carry
        // the body its Content-Length announces. The binding turns HEAD into GET.
        $method !== 'GET'
        || !is_string($target) || !str_starts_with($target, '/') || strlen($target) > 8192
        || preg_match('/[\x00-\x20\x7f]/', $target) === 1
        || ($host !== null && (!is_string($host) || preg_match('/^[A-Za-z0-9.-]{1,253}(?::[0-9]{1,5})?$/', $host) !== 1))
    ) {
        _stattic_problem_refused(400, 'assets_request_invalid', 'Static-asset request is not valid.');
    }
    $path = _stattic_canonical_request_path(_stattic_request_uri_path($target));
    if ($path === null || _stattic_path_is_reserved($path)) {
        _stattic_opaque_not_found();
    }
    // Without a visitor (a scheduled handler) the read resolves on the relay's
    // own hostname, which serves the live version.
    $requestHost = _stattic_normalize_host_authority(is_string($host) ? $host : (string) ($_SERVER['HTTP_HOST'] ?? ''));

    _stattic_functions_relay_reset_server_headers();
    foreach (STATTIC_FUNCTIONS_ASSETS_REQUEST_HEADERS as $name) {
        $value = $headers[$name] ?? null;
        if (is_string($value) && $value !== '' && strlen($value) <= 8192 && preg_match('/[\r\n\x00]/', $value) !== 1) {
            $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
    }
    $query = (string) (parse_url($target, PHP_URL_QUERY) ?? '');
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $target;
    $_SERVER['QUERY_STRING'] = $query;
    $_SERVER['HTTP_HOST'] = $requestHost;
    $_SERVER['SERVER_NAME'] = $requestHost;
    parse_str($query, $_GET);
    $_POST = [];
    // What the CGI layer would have parsed from the forwarded Cookie header:
    // the first occurrence of a name wins, and values are URL-decoded.
    $_COOKIE = [];
    foreach (explode(';', (string) ($_SERVER['HTTP_COOKIE'] ?? '')) as $pair) {
        [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
        $name = strtr(trim($name), ['.' => '_', ' ' => '_', '[' => '_']);
        if ($name !== '' && !array_key_exists($name, $_COOKIE)) {
            $_COOKIE[$name] = urldecode($value);
        }
    }

    // The nonce of the dispatch the worker is answering, which the binding
    // hands back so a decorated page is stamped for exactly that dispatch.
    $nonce = is_array($frame) ? ($frame['nonce'] ?? null) : null;
    $GLOBALS['SPACEFAST_FUNCTIONS_ASSETS_REQUEST'] = [
        'space_id' => $spaceId,
        'version_id' => (string) $claims['version_id'],
        'nonce' => is_string($nonce) && preg_match('/^[a-f0-9]{32}$/', $nonce) === 1 ? $nonce : '',
    ];
    require_once __DIR__ . '/serve.php';
    _stattic_serve_request($privateRoot, $method, $target, $path, $requestHost);
    // Only a deferred WordPress page returns, and a Functions version has none.
    _stattic_opaque_not_found();
}

/**
 * A CF Worker's `env.SPACEPRESS` / `env.APP` relay call: dispatches directly to
 * this version's SpacePress WordPress REST / Abilities API in-process
 * (`/wp-json/spacepress/v1/...`, `/wp-json/wp-abilities/v1/...`,
 * `/wp-json/spacepress-identity/v1/...`), forwarding visitor auth cookies when
 * present or establishing the Space service principal otherwise. Returns only
 * when deferring the WordPress boot past the provider's auto_prepend pass.
 */
function _stattic_functions_spacepress_serve(
    string $privateRoot,
    string $spaceId,
    array $claims,
    string $body,
    array $serving
): void {
    $frame = json_decode($body, true);
    if (!is_array($frame)) {
        _stattic_problem_refused(400, 'spacepress_request_invalid', 'SpacePress relay frame must be a JSON object.');
    }
    $method = strtoupper(is_string($frame['method'] ?? null) && $frame['method'] !== '' ? $frame['method'] : 'GET');
    if (!in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        _stattic_problem_refused(400, 'spacepress_request_invalid', 'SpacePress relay method is not supported.');
    }
    $target = is_string($frame['path'] ?? null) ? $frame['path'] : '';
    $host = $frame['host'] ?? null;
    $headers = is_array($frame['headers'] ?? null) ? array_change_key_case($frame['headers'], CASE_LOWER) : [];
    if (
        $target === ''
        || !str_starts_with($target, '/')
        || strlen($target) > 8192
        || preg_match('/[\x00-\x20\x7f]/', $target) === 1
        || ($host !== null && (!is_string($host) || preg_match('/^[A-Za-z0-9.-]{1,253}(?::[0-9]{1,5})?$/', $host) !== 1))
    ) {
        _stattic_problem_refused(400, 'spacepress_request_invalid', 'SpacePress relay path or host is invalid.');
    }

    require_once __DIR__ . '/../shared/spacepress.php';
    require_once __DIR__ . '/../shared/wordpress-scope.php';

    $targetParts = explode('?', $target, 2);
    $rawPath = $targetParts[0];
    $query = $targetParts[1] ?? '';
    $canonicalPath = _stattic_canonical_request_path($rawPath);
    if ($canonicalPath === null) {
        _stattic_problem_refused(400, 'spacepress_request_invalid', 'SpacePress relay path is invalid.');
    }
    if (!str_starts_with($canonicalPath, '/wp-json/')) {
        $canonicalPath = SPACEFAST_SPACEPRESS_API_PREFIX . ($canonicalPath === '/' ? '' : $canonicalPath);
    }
    $allowedPrefix = $canonicalPath === SPACEFAST_SPACEPRESS_API_PREFIX
        || str_starts_with($canonicalPath, SPACEFAST_SPACEPRESS_API_PREFIX . '/')
        || $canonicalPath === SPACEFAST_SPACEPRESS_IDENTITY_API_PREFIX
        || str_starts_with($canonicalPath, SPACEFAST_SPACEPRESS_IDENTITY_API_PREFIX . '/')
        || $canonicalPath === '/wp-json/wp-abilities/v1'
        || str_starts_with($canonicalPath, '/wp-json/wp-abilities/v1/');
    if (!$allowedPrefix) {
        _stattic_problem_refused(403, 'spacepress_route_forbidden', 'SpacePress relay targets only SpacePress REST and Abilities routes.');
    }

    $versionId = (string) $claims['version_id'];
    $serving['space_id'] = $spaceId;
    $serving['version_id'] = $versionId;
    // The token names the version; the call arrives on the Space's default
    // hostname whatever that version is. A version production does not serve
    // runs on its own preview database, as on its own link, never on the site's.
    require_once __DIR__ . '/../shared/spacepress-preview.php';
    $selectServing = $serving;
    try {
        if (_stattic_spacepress_serving_lane($privateRoot, $spaceId, $versionId) === 'preview') {
            $selectServing['immutable'] = true;
        }
        $selected = _stattic_spacepress_select($privateRoot, $spaceId, $versionId, $selectServing);
    } catch (RuntimeException $error) {
        _stattic_problem_refused(503, 'spacepress_unavailable', $error->getMessage());
    }
    if (!$selected) {
        _stattic_problem_refused(404, 'spacepress_not_configured', 'This version does not include a SpacePress app.');
    }

    $wpLoad = dirname($privateRoot, 2) . '/wp-load.php';
    if (!is_file($wpLoad)) {
        _stattic_problem_refused(503, 'spacepress_wordpress_unavailable', 'WordPress is not available on this host.');
    }

    $visitorHost = $_SERVER[SPACEFAST_FUNCTIONS_RELAY_SERVER_VARS['visitorHost']] ?? null;
    $requestHost = _stattic_normalize_host_authority(
        is_string($host) ? $host : (is_string($visitorHost) && $visitorHost !== '' ? $visitorHost : (string) ($_SERVER['HTTP_HOST'] ?? ''))
    );

    // Strip relay credentials (especially HTTP_AUTHORIZATION carrying the relay JWT)
    // before booting WordPress so the relay token can never be read as a visitor credential.
    $forwardedCookieHeader = is_string($headers['cookie'] ?? null) && $headers['cookie'] !== ''
        ? $headers['cookie']
        : (is_string($_SERVER[SPACEFAST_FUNCTIONS_RELAY_SERVER_VARS['visitorCookie']] ?? null)
            ? $_SERVER[SPACEFAST_FUNCTIONS_RELAY_SERVER_VARS['visitorCookie']]
            : '');
    _stattic_functions_relay_reset_server_headers();

    $cleanHeaders = [];
    foreach (STATTIC_FUNCTIONS_SPACEPRESS_REQUEST_HEADERS as $name) {
        $value = $headers[$name] ?? null;
        if (is_string($value) && $value !== '' && strlen($value) <= 8192 && preg_match('/[\r\n\x00]/', $value) !== 1) {
            if ($name === 'cookie') {
                continue;
            }
            $cleanHeaders[$name] = $value;
            if ($name === 'content-type') {
                $_SERVER['CONTENT_TYPE'] = $value;
            } else {
                $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
            }
        }
    }

    // Forward visitor auth cookies (excluding platform-only admin cookies), or
    // establish the Space service principal when no visitor cookie is present.
    $_COOKIE = [];
    $filteredCookiePairs = [];
    if ($forwardedCookieHeader !== '' && strlen($forwardedCookieHeader) <= 8192 && preg_match('/[\r\n\x00]/', $forwardedCookieHeader) !== 1) {
        foreach (explode(';', $forwardedCookieHeader) as $pair) {
            $trimmed = trim($pair);
            if ($trimmed === '' || !str_contains($trimmed, '=')) {
                continue;
            }
            [$rawName, $rawValue] = explode('=', $trimmed, 2);
            $cookieName = trim($rawName);
            if (
                $cookieName === ''
                || $cookieName === '__Host-spacefast_content_admin'
                || $cookieName === 'spacefast_content_admin'
            ) {
                continue;
            }
            $filteredCookiePairs[] = $cookieName . '=' . $rawValue;
            $phpName = strtr($cookieName, ['.' => '_', ' ' => '_', '[' => '_']);
            if (!array_key_exists($phpName, $_COOKIE)) {
                $_COOKIE[$phpName] = urldecode($rawValue);
            }
        }
    }
    if ($filteredCookiePairs !== []) {
        $_SERVER['HTTP_COOKIE'] = implode('; ', $filteredCookiePairs);
        unset($GLOBALS['SPACEFAST_SPACEPRESS_SERVICE_PRINCIPAL']);
    } else {
        $principal = [
            'kind' => 'service',
            'subject' => 'service:' . $spaceId,
            'space_id' => $spaceId,
            'version_id' => $versionId,
            'wordpress_role' => 'editor',
        ];
        $GLOBALS['SPACEFAST_SPACEPRESS_SERVICE_PRINCIPAL'] = $principal;
        $GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'] = $principal;
    }

    $requestUri = $canonicalPath . ($query === '' ? '' : '?' . $query);
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $requestUri;
    $_SERVER['QUERY_STRING'] = $query;
    $_SERVER['HTTP_HOST'] = $requestHost;
    $_SERVER['SERVER_NAME'] = $requestHost;
    parse_str($query, $_GET);
    $_POST = [];

    $requestBody = '';
    if (array_key_exists('body', $frame)) {
        if (is_string($frame['body'])) {
            $requestBody = $frame['body'];
        } elseif (is_array($frame['body'])) {
            $encoded = json_encode($frame['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $requestBody = is_string($encoded) ? $encoded : '';
            $cleanHeaders['content-type'] ??= 'application/json';
        }
    }

    $GLOBALS['SPACEFAST_PAGE_SERVING'] = $serving;
    if (!defined('WP_USE_THEMES')) {
        define('WP_USE_THEMES', false);
    }
    if (!defined('REST_REQUEST')) {
        define('REST_REQUEST', true);
    }

    $prepared = [
        'wp_load' => $wpLoad,
        'method' => $method,
        'canonical_path' => $canonicalPath,
        'clean_headers' => $cleanHeaders,
        'request_body' => $requestBody,
    ];

    // Inside the provider's auto_prepend pass, /scripts/env.php has not yet
    // defined DB_NAME/DB_USER/DB_HOST or WP_CONTENT_DIR. Defer the WordPress
    // boot and REST dispatch to the document-root reentry pass without re-reading
    // php://input or re-verifying the relay JWT (whose Authorization header was
    // stripped above).
    if (!empty($GLOBALS['SPACEFAST_RUNTIME_DOCUMENT_ROOT_REENTRY'])) {
        $GLOBALS['SPACEFAST_RUNTIME_DEFERRED_FUNCTIONS_SPACEPRESS'] = $prepared;
        $GLOBALS['SPACEFAST_RUNTIME_DEFERRED_REQUEST'] = [
            'private_root' => $privateRoot,
            'method' => $method,
            'uri' => $requestUri,
            'path' => $canonicalPath,
            'host' => $requestHost,
        ];
        return;
    }

    _stattic_functions_spacepress_dispatch($prepared);
}

/**
 * Complete a prepared SpacePress relay call once WordPress's environment is ready.
 * Never returns.
 */
function _stattic_functions_spacepress_dispatch(array $prepared): never
{
    require_once __DIR__ . '/../shared/wordpress-scope.php';

    if (!function_exists('rest_get_server')) {
        ob_start();
        require_once (string) $prepared['wp_load'];
        _stattic_wordpress_lane_refuse_page_cache();
        ob_end_clean();
    } else {
        _stattic_wordpress_lane_refuse_page_cache();
    }

    if (!class_exists('WP_REST_Request') || !function_exists('rest_get_server')) {
        _stattic_problem_refused(503, 'spacepress_rest_unavailable', 'WordPress REST API is unavailable.');
    }

    $method = (string) $prepared['method'];
    $canonicalPath = (string) $prepared['canonical_path'];
    $cleanHeaders = is_array($prepared['clean_headers'] ?? null) ? $prepared['clean_headers'] : [];
    $requestBody = (string) ($prepared['request_body'] ?? '');

    $restRoute = substr($canonicalPath, strlen('/wp-json'));
    $restRequest = new WP_REST_Request($method === 'HEAD' ? 'GET' : $method, $restRoute);
    $restRequest->set_query_params($_GET);
    foreach ($cleanHeaders as $headerName => $headerValue) {
        $restRequest->set_header($headerName, $headerValue);
    }
    if ($requestBody !== '') {
        $restRequest->set_body($requestBody);
    }

    $server = rest_get_server();
    $response = $server->dispatch($restRequest);
    $status = (int) $response->get_status();
    $responseHeaders = ['Cache-Control' => 'no-store'];
    foreach ($response->get_headers() as $headerName => $headerValue) {
        $lower = strtolower((string) $headerName);
        if (
            in_array($lower, ['cache-control', 'content-length', 'transfer-encoding', 'connection', 'set-cookie'], true)
            || str_starts_with($lower, 'x-spacefast-')
            || str_starts_with($lower, 'x-stattic-')
            || str_starts_with($lower, 'x-accel-')
        ) {
            continue;
        }
        if (is_scalar($headerValue)) {
            $responseHeaders[(string) $headerName] = (string) $headerValue;
        }
    }
    $data = $server->response_to_data($response, false);
    $encodedResponse = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    _stattic_response_send(
        $status,
        is_string($encodedResponse) ? $encodedResponse : 'null',
        'application/json; charset=utf-8',
        $responseHeaders
    );
}

// Tail events from a dispatched worker, on the relay credential. Delivery is
// best-effort by design: a worker whose logs cannot be stored still serves.
function _stattic_functions_logs_serve(string $privateRoot, string $spaceId, string $requestMethod, array $serving): void
{
    if ($requestMethod !== 'POST') {
        _stattic_method_not_allowed('POST', ['code' => 'method_not_allowed', 'message' => 'Log intake accepts POST.']);
    }
    $claims = _stattic_functions_relay_claims($privateRoot, $spaceId, _stattic_functions_relay_bearer(), $serving);
    if ($claims === null) {
        _stattic_problem_refused(401, 'relay_unauthorized', 'Relay credential is not valid.');
    }
    $body = _stattic_bounded_request_body(STATTIC_FUNCTIONS_LOG_MAX_BODY_BYTES);
    if ($body === null) {
        _stattic_problem_refused(413, 'relay_payload_too_large', 'Log delivery exceeds the size limit.');
    }

    _stattic_functions_log_append((string) $claims['version_id'], $body);
    _stattic_response_send(202, '{"ok":true}', 'application/json; charset=utf-8', [
        'Cache-Control' => 'no-store',
    ]);
}

/**
 * A worker's tail delivery, written into the one place its output can be read
 * back from.
 *
 * The worker runs on Cloudflare with no route to the control plane, so it tails
 * to the origin that dispatched it; the origin writes to PHP's error log, which
 * the provider ships and serves back. This is the hop that connects a Functions
 * handler's `console.log` to `sf logs runtime`.
 */
function _stattic_functions_log_append(string $versionId, string $body): void
{
    $decoded = json_decode($body, true);
    foreach (is_array($decoded) && array_is_list($decoded) ? $decoded : [$decoded] as $record) {
        if (is_array($record)) {
            _stattic_runtime_log_write($record, $versionId, 'worker');
        }
    }
}
