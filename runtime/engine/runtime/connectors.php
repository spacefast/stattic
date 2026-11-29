<?php
declare(strict_types=1);

// A version's connector roles, served to its own pages at
// `/__spacefast/connectors/<role>/...`. serve.php dispatches here only after the
// Space access check admitted this path, the same check every page passes, so a
// page's data is never more public than the Space. Every answer is
// `private, no-store`: it belongs to one viewer, or to a Space that viewer was
// allowed to read.
//
// The control plane decides everything about the call (role, tool list, pinned
// arguments, read-only kinds, policy, approvals). This file only proves who is
// asking and from where, and relays the verdict.

require_once __DIR__ . '/../shared/request-origin.php';
require_once __DIR__ . '/../shared/artifacts.php';
require_once __DIR__ . '/../shared/bootstrap-config.php';
require_once __DIR__ . '/../shared/response.php';
require_once __DIR__ . '/../shared/egress.php';
require_once __DIR__ . '/../shared/http.php';
require_once __DIR__ . '/access-rules.php';

const STATTIC_CONNECTORS_MAX_BODY_BYTES = 64 * 1024;
const STATTIC_CONNECTORS_ARGS_PARAM = '__args';
// The control plane holds a call up to 25 s for an approval; the transport
// waits a little longer so a parked run comes back as its state, not a timeout.
const STATTIC_CONNECTORS_CALL_TIMEOUT_SECONDS = 30;
// Call states a page renders as an empty state rather than an error.
const STATTIC_CONNECTORS_PAGE_STATES = ['unbound', 'connect_required', 'reconnect_required', 'approval_pending', 'running'];
// A role reason (`approval_declined`, `oauth_app_error`, ...) the page may read
// beside the state or problem code; the control plane owns the vocabulary.
const STATTIC_CONNECTORS_REASON_PATTERN = '/\A[a-z][a-z0-9_]{0,63}\z/D';
// A visitor connect's return page, in bytes. The control plane takes a
// `returnTo` of up to 4096, and a signed-out viewer's trip nests the page,
// encoded, inside the sign-in return, whose pages take up to 2048.
const STATTIC_CONNECTORS_RETURN_TO_MAX_BYTES = 2048;
// A control-plane refusal before any run, as the reason a failed run with the
// same code carries (control plane `RUN_FAILURE_STATE`).
const STATTIC_CONNECTORS_PROBLEM_REASONS = ['connector_tool_blocked' => 'policy_blocked'];
const STATTIC_CONNECTORS_RESPONSE_HEADERS = [
    'Cache-Control' => STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE,
    STATTIC_EDGE_CACHE_HEADER => 'no-cache',
];
// Upstream headers a page may read from an HTTP tool: pagination, caching and
// rate limits only. Anything else (`set-cookie`, `x-account-id`, echoed
// credentials) never reaches a viewer.
// BEGIN GENERATED connector response headers — DO NOT EDIT
// Source: packages/common/src/contracts/connectors.ts.
// Regenerate: bun --filter @spacefast/control-plane runtime:codegen-policy
const STATTIC_CONNECTORS_SAFE_UPSTREAM_HEADERS = [
    'age',
    'cache-control',
    'content-type',
    'date',
    'etag',
    'last-modified',
    'link',
    'ratelimit-limit',
    'ratelimit-policy',
    'ratelimit-remaining',
    'ratelimit-reset',
    'retry-after',
    'vary',
    'x-next-cursor',
    'x-page',
    'x-per-page',
    'x-ratelimit-limit',
    'x-ratelimit-remaining',
    'x-ratelimit-reset',
    'x-ratelimit-resource',
    'x-ratelimit-used',
    'x-total-count',
];
// END GENERATED connector response headers

function _stattic_connectors_refuse(int $status, string $code, string $message): never
{
    _stattic_problem_response($status, $code, $message, [], STATTIC_CONNECTORS_RESPONSE_HEADERS);
}

/**
 * The viewer, as the same subject a Zero handler sends for them: the Space
 * Users account when the Space has Users on, otherwise the signed-in access
 * principal; null when signed out. Read from the session alone, never from a
 * request header, so a page cannot name its own visitor.
 *
 * `$navigation` marks `connect` and `callback`: top-level GETs that arrive at
 * the end of a cross-site redirect chain (the Users sign-in, the provider),
 * which the Users origin rule would refuse. Neither acts for anyone but the
 * viewer, and the sealed OAuth state binds a callback to the one who started it.
 *
 * @return array{subject: string}|null
 */
function _stattic_connectors_visitor(array $serving, string $host, bool $navigation = false): ?array
{
    if (_stattic_connectors_users_enabled($serving)) {
        require_once __DIR__ . '/space-users.php';
        $auth = _stattic_space_users_request_auth($serving, $host, !$navigation);
        return is_string($auth['userId'] ?? null) ? ['subject' => $auth['userId']] : null;
    }
    if (_stattic_visitor_cookie_from_request() === '') {
        return null;
    }
    $verified = _stattic_verify_cookie_identity($serving, $host);
    $principal = _stattic_access_identity_principal($verified);
    if (!_stattic_access_principal_is_identified($principal)) {
        return null;
    }
    $visitor = ['subject' => $principal];
    $proof = _stattic_access_identity_visitor_proof($verified);
    if ($proof !== null) {
        $visitor['proof'] = $proof;
    }
    return $visitor;
}

function _stattic_connectors_users_enabled(array $serving): bool
{
    return ($serving['users']['enabled'] ?? false) === true;
}

/**
 * Where a signed-out viewer signs in before returning to `$return`: the
 * Space's own Users sign-in when Users is on (the first provider it enables),
 * otherwise the hosted account flow.
 */
function _stattic_connectors_sign_in_url(array $serving, string $return): string
{
    if (!_stattic_connectors_users_enabled($serving)) {
        return STATTIC_ACCESS_ACCOUNT_START_PATH . '?return=' . rawurlencode($return);
    }
    $providers = is_array($serving['users']['providers'] ?? null) ? $serving['users']['providers'] : [];
    $provider = match (true) {
        ($providers['spacefast']['enabled'] ?? false) === true => 'spacefast',
        ($providers['google']['mode'] ?? 'disabled') !== 'disabled' => 'google',
        ($providers['gravatar']['enabled'] ?? false) === true => 'gravatar',
        default => 'spacefast',
    };
    return STATTIC_ZERO_CANONICAL_NAMESPACE_PATH . '/auth/start?provider=' . $provider . '&returnTo=' . rawurlencode($return);
}

/**
 * A data read from the Space's own pages. Refused when the browser says it
 * came from elsewhere: `Sec-Fetch-Site` other than same-origin, or an `Origin`
 * that is not this host. A same-origin GET may carry neither (Safari before
 * 16.4 sends no fetch metadata, and browsers omit Origin on same-origin GET),
 * so a request with neither is allowed. That admits a non-browser caller too,
 * but one could forge both headers anyway: this check keeps other sites'
 * pages from reading with the viewer's cookies, nothing more. Callers outside
 * the Space use the Spacefast API with their own credential.
 */
function _stattic_connectors_not_cross_site(string $host): bool
{
    $origin = strtolower(trim((string) ($_SERVER['HTTP_ORIGIN'] ?? '')));
    $site = strtolower(trim((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
    if ($site !== '' && $site !== 'same-origin') {
        return false;
    }
    return $origin === '' || hash_equals(strtolower(_stattic_runtime_request_origin($host)), $origin);
}

/**
 * GET: every query parameter is a string argument, and `__args` carries a JSON
 * object whose typed values win. The access flow's own parameters (`__`, the
 * `sf_access*` hints) are the runtime's, never the tool's. POST: the JSON body
 * is the arguments.
 *
 * @return array<string,mixed>
 */
function _stattic_connectors_call_args(string $method): array
{
    if ($method === 'POST') {
        $body = _stattic_bounded_request_body(STATTIC_CONNECTORS_MAX_BODY_BYTES);
        if ($body === null) {
            _stattic_connectors_refuse(413, 'runtime_request_body_too_large', 'Send at most 64 KiB of arguments.');
        }
        $args = trim($body) === '' ? [] : json_decode($body, true);
        if (!is_array($args) || array_is_list($args) && $args !== []) {
            _stattic_connectors_refuse(400, 'validation_error', 'Send the arguments as a JSON object.');
        }
        return $args;
    }
    $args = [];
    foreach (_stattic_runtime_query_pairs((string) ($_SERVER['QUERY_STRING'] ?? '')) as [$name, $raw]) {
        if ($name === '' || $raw === null || $name === STATTIC_CONNECTORS_ARGS_PARAM || in_array($name, STATTIC_ACCESS_FLOW_PARAMS, true)) {
            continue;
        }
        $args[$name] = rawurldecode(str_replace('+', '%20', $raw));
    }
    $typed = _stattic_runtime_raw_query_param(STATTIC_CONNECTORS_ARGS_PARAM);
    if (is_string($typed)) {
        $decoded = json_decode(rawurldecode(str_replace('+', '%20', $typed)), true);
        if (!is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
            _stattic_connectors_refuse(400, 'validation_error', 'The __args parameter must be a JSON object.');
        }
        $args = array_replace($args, $decoded);
    }
    return $args;
}

/**
 * `/__spacefast/client.js`: the no-build page client, as a tiny same-origin
 * module that re-exports the real one from Spacefast's CDN (Cast's
 * `sdk/v1/client.js`), whatever it exports: `export *` keeps it in step with
 * `@spacefast/client` with nothing to maintain here. The client has no
 * default export. The engine ships none of the client's code. Every URL
 * the client calls is relative to the page, so it acts on this Space.
 * `/__spacefast/chunks/*` is gone with the code it served.
 */
function _stattic_space_client_serve(string $requestPath): never
{
    $method = _stattic_runtime_request_method();
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        _stattic_method_not_allowed('GET, HEAD');
    }
    require_once __DIR__ . '/spacefast-sdk.php';
    $base = $requestPath === STATTIC_SPACE_CLIENT_PATH
        ? _stattic_spacefast_sdk_base_url(_stattic_spacefast_sdk_config(_stattic_page_serving()))
        : null;
    if ($base === null) {
        _stattic_connectors_refuse(404, 'not_found', 'This client module does not exist.');
    }
    $source = json_encode($base . '/sdk/v1/client.js', JSON_UNESCAPED_SLASHES);
    $body = 'export*from' . $source . ";\n";
    $etag = '"' . hash('sha256', $body) . '"';
    header('Content-Type: text/javascript; charset=utf-8', true);
    header('X-Content-Type-Options: nosniff', true);
    header('Cache-Control: public, max-age=0, must-revalidate', true);
    header('ETag: ' . $etag, true);
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    header('Content-Length: ' . strlen($body), true);
    if ($method !== 'HEAD') {
        echo $body;
    }
    exit;
}

/**
 * `/__spacefast/client.d.ts`: the version's declaration file. Behind
 * the same access check as the data, since role and tool names are the Space's.
 */
function _stattic_space_client_serve_types(string $versionRoot, string $method): never
{
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        _stattic_method_not_allowed('GET, HEAD', ['code' => 'method_not_allowed', 'message' => '', 'headers' => STATTIC_CONNECTORS_RESPONSE_HEADERS]);
    }
    $path = $versionRoot . '/' . STATTIC_SPACE_CLIENT_TYPES_PATH;
    $body = is_file($path) ? file_get_contents($path) : false;
    if (!is_string($body)) {
        _stattic_connectors_refuse(404, 'not_found', 'This version has no client types. Publish this Space again.');
    }
    $headers = STATTIC_CONNECTORS_RESPONSE_HEADERS + ['X-Content-Type-Options' => 'nosniff'];
    _stattic_response_send(200, $body, 'application/typescript; charset=utf-8', $headers);
}

function _stattic_connectors_serve(string $privateRoot, string $versionRoot, array $serving, string $host, string $path, string $method): never
{
    if ($path === STATTIC_SPACE_CLIENT_TYPES_URL_PATH) {
        _stattic_space_client_serve_types($versionRoot, $method);
    }
    $route = _stattic_connectors_route($path);
    if ($route === null && str_starts_with($path, STATTIC_RUNTIME_NAMESPACE_PATH . '/zero/connectors/')) {
        require_once __DIR__ . '/../deprecated/zero-0.8/connectors.php';
        $route = _stattic_legacy_zero_connectors_route($path);
    }
    if ($route === null) {
        _stattic_connectors_refuse(404, 'connector_role_unknown', 'This Space has no such connector role.');
    }
    $token = _stattic_connectors_token($versionRoot);
    // A version that declares no roles has no credential: every role is unknown.
    if ($token === '') {
        _stattic_connectors_refuse(404, 'connector_role_unknown', 'This Space has no such connector role.');
    }
    $apiUrl = rtrim(_stattic_config_value('SPACEFAST_API_BASE_URL'), '/');
    if (!_stattic_platform_destination_allowed($apiUrl)) {
        _stattic_connectors_refuse(503, 'connectors_unavailable', 'Connections are unavailable. Try again.');
    }
    // Every call below holds this worker on the control plane for up to 30 s,
    // so it shares the box's blocking slot pool to preserve callback reserve.
    require_once __DIR__ . '/../shared/admission.php';
    _stattic_admission_acquire_connector($privateRoot, $serving);
    if (isset($route['operation'])) {
        _stattic_connectors_serve_visitor($serving, $host, $method, $route, $token, $apiUrl);
    }
    if (!in_array($method, ['GET', 'POST'], true)) {
        _stattic_method_not_allowed('GET, POST', ['code' => 'method_not_allowed', 'message' => 'Use GET to read or POST to write.', 'headers' => STATTIC_CONNECTORS_RESPONSE_HEADERS]);
    }
    // Cookies reach a role only from the Space's own pages: a write proves its
    // origin, and a read must not come from another site.
    if ($method === 'POST' ? !_stattic_access_same_origin_post($host) : !_stattic_connectors_not_cross_site($host)) {
        _stattic_connectors_refuse(403, 'browser_origin_not_allowed', 'Call this Space\'s connectors from its own pages. Elsewhere, use the Spacefast API.');
    }
    $call = [
        'surface' => 'page',
        'role' => $route['role'],
        'tool' => $route['tool'],
        'args' => (object) _stattic_connectors_call_args($method),
        'visitor' => _stattic_connectors_visitor($serving, $host),
        'handler' => ['name' => 'page', 'mode' => $method === 'GET' ? 'read' : 'write'],
        'acceptsSharedReads' => true,
    ];
    $requestId = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    if ($requestId !== '' && strlen($requestId) <= 255 && preg_match('/[\x00-\x1F\x7F]/', $requestId) !== 1) {
        $call['requestId'] = $requestId;
    }
    $result = _stattic_connectors_post($apiUrl . '/v1/runtime/connectors/calls', $token, $call, STATTIC_CONNECTORS_CALL_TIMEOUT_SECONDS, $serving);
    $answer = json_decode($result['body'], true);
    if ($result['error'] !== null || !is_array($answer)) {
        _stattic_connectors_refuse(502, 'connectors_unavailable', 'Connections are unavailable. Try again.');
    }
    // A 401 is about this runtime's credential, never the viewer's.
    if ($result['status'] === 401 || $result['status'] >= 500) {
        _stattic_connectors_refuse(502, 'connectors_unavailable', 'Connections are unavailable. Try again.');
    }
    if ($result['status'] >= 400) {
        // The control plane's verdict, code and pointer included.
        $code = is_string($answer['code'] ?? null) ? $answer['code'] : 'connectors_unavailable';
        $extra = is_string($answer['pointer'] ?? null) ? ['pointer' => $answer['pointer']] : [];
        if (isset(STATTIC_CONNECTORS_PROBLEM_REASONS[$code])) {
            $extra['reason'] = STATTIC_CONNECTORS_PROBLEM_REASONS[$code];
        }
        _stattic_problem_response($result['status'], $code, is_string($answer['detail'] ?? null) ? $answer['detail'] : '', $extra, STATTIC_CONNECTORS_RESPONSE_HEADERS);
    }
    $state = is_array($answer['state'] ?? null) ? $answer['state'] : [];
    $code = is_string($state['code'] ?? null) ? $state['code'] : '';
    if ($code === 'ok') {
        $result = $answer['result'] ?? null;
        $body = ['data' => $result, 'state' => 'ok'];
        // A tool's result is Executor's `{ok: true, data, http?}`: the page gets
        // the provider's payload as `data`, and an HTTP tool's upstream status
        // and headers (pagination, rate limits) as `http`.
        if (is_array($result) && ($result['ok'] ?? null) === true && array_key_exists('data', $result)) {
            $body['data'] = $result['data'];
            if (is_array($result['http'] ?? null)) {
                $body['http'] = _stattic_connectors_safe_http($result['http']);
            }
        }
        if (is_string($state['cachedAt'] ?? null)) {
            $body['cachedAt'] = $state['cachedAt'];
        }
        if (($state['stale'] ?? null) === true) {
            $body['stale'] = true;
        }
        _stattic_connectors_send($body);
    }
    if ($code === 'approval_pending' && ($state['pendingReason'] ?? null) === 'running') {
        $code = 'running';
    }
    $reason = is_string($state['reason'] ?? null) && preg_match(STATTIC_CONNECTORS_REASON_PATTERN, $state['reason']) === 1
        ? ['reason' => $state['reason']]
        : [];
    if (in_array($code, STATTIC_CONNECTORS_PAGE_STATES, true)) {
        $body = ['data' => null, 'state' => $code, 'message' => (string) ($state['message'] ?? '')] + $reason;
        foreach (['connectUrl', 'approvalUrl'] as $link) {
            if (is_string($state[$link] ?? null) && $state[$link] !== '') {
                $body[$link] = $state[$link];
            }
        }
        _stattic_connectors_send($body);
    }
    // `forbidden` and `unavailable` are failures a page cannot wait out. The
    // code stays one of the two older clients know; `reason` says which.
    $status = $code === 'forbidden' ? 403 : 503;
    _stattic_problem_response(
        $status,
        $code === 'forbidden' ? 'connection_forbidden' : 'connectors_unavailable',
        (string) ($state['message'] ?? ''),
        $reason,
        STATTIC_CONNECTORS_RESPONSE_HEADERS
    );
}

/**
 * The Space page a viewer's account flow returns to, or null when `$candidate`
 * names none. Every source goes through here: a link's `return_to`, the
 * Referer of a link built without it (the control plane's, an older
 * client's), and the control plane's answer at callback. It is the page as it
 * leaves the Space (`_stattic_leaving_return`), never a runtime or access
 * route; a raw space or a target that is no page at all is none. The target
 * fits what the control plane accepts, keeping the bare path when it would
 * not.
 */
function _stattic_connectors_page_target(string $candidate): ?string
{
    // Raw spaces are never a page a browser would keep as sent: it trims or
    // rewrites them after this check.
    if (str_contains($candidate, ' ')) {
        return null;
    }
    $target = _stattic_leaving_return($candidate, false);
    if ($target === '/' && _stattic_return_page_path($candidate) !== '/') {
        return null;
    }
    if (strlen($target) <= STATTIC_CONNECTORS_RETURN_TO_MAX_BYTES) {
        return $target;
    }
    $path = _stattic_return_page_path($target);
    return strlen($path) <= STATTIC_CONNECTORS_RETURN_TO_MAX_BYTES ? $path : null;
}

/** The page a same-origin Referer names, as a page target. */
function _stattic_connectors_referring_page(string $host): ?string
{
    $referer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
    $parts = $referer === '' ? false : parse_url($referer);
    if (!is_array($parts) || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }
    $origin = strtolower((string) ($parts['scheme'] ?? '')) . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (!hash_equals(strtolower(_stattic_runtime_request_origin($host)), $origin)) {
        return null;
    }
    return _stattic_connectors_page_target((string) ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''));
}

/**
 * A JSON POST to the control plane: under the Space token and the version it
 * serves when the control plane has registered this box's key, else (or when a
 * rolled-back control plane refuses it) under the version's connectors
 * credential.
 */
function _stattic_connectors_post(string $url, string $token, array $body, int $timeout, array $serving = []): array
{
    require_once __DIR__ . '/../shared/space-identity.php';
    $versionId = is_string($serving['version_id'] ?? null) ? $serving['version_id'] : '';
    return _stattic_space_identity_send(
        $versionId !== '' ? $serving : [],
        static fn (?string $authorization): array => _stattic_http_request([
            'url' => $url,
            'method' => 'POST',
            'headers' => [
                $authorization ?? 'Authorization: Bearer ' . $token,
                ...($authorization !== null ? ['Spacefast-Version-Id: ' . $versionId] : []),
                'Content-Type: application/json',
            ],
            'body' => json_encode($body, JSON_UNESCAPED_SLASHES),
            'connect_timeout' => 5,
            'timeout' => $timeout,
            'schemes' => ['https', 'http'],
        ]),
    );
}

/** An HTTP tool's `{status, headers}` with only the allowlisted headers, lowercased. */
function _stattic_connectors_safe_http(array $http): array
{
    $headers = [];
    foreach (is_array($http['headers'] ?? null) ? $http['headers'] : [] as $name => $value) {
        $key = strtolower((string) $name);
        if (is_string($value) && in_array($key, STATTIC_CONNECTORS_SAFE_UPSTREAM_HEADERS, true)) {
            $headers[$key] = $value;
        }
    }
    $http['headers'] = (object) $headers;
    return $http;
}

function _stattic_connectors_send(array $body): never
{
    _stattic_response_send(200, json_encode($body, JSON_UNESCAPED_SLASHES) . "\n", 'application/json; charset=utf-8', STATTIC_CONNECTORS_RESPONSE_HEADERS);
}

/**
 * A visitor role's own account: `connect` starts the provider sign-in,
 * `callback` completes it in the popup, `disconnect` (POST, same origin) forgets
 * it. A viewer who is not signed in is sent to sign in first and returns here.
 */
function _stattic_connectors_serve_visitor(array $serving, string $host, string $method, array $route, string $token, string $apiUrl): never
{
    ['role' => $role, 'operation' => $operation] = $route;
    // Each operation has an effect upstream, so none answers HEAD.
    $methods = $route['methods'] ?? ($operation === 'disconnect' ? ['POST'] : ['GET']);
    if (!in_array($method, $methods, true)) {
        _stattic_method_not_allowed(implode(', ', $methods), ['code' => 'method_not_allowed', 'message' => '', 'headers' => STATTIC_CONNECTORS_RESPONSE_HEADERS]);
    }
    if ($operation === 'disconnect' && !_stattic_access_same_origin_post($host)) {
        _stattic_connectors_refuse(403, 'browser_origin_not_allowed', 'Disconnect from this Space.');
    }
    $origin = _stattic_runtime_request_origin($host);
    $visitor = _stattic_connectors_visitor($serving, $host, $operation !== 'disconnect');
    // A link's own `return_to` decides, and a page it names that is not one
    // (or a value that is not a string) returns to the Space's root; only a
    // link without one asks the Referer.
    $returnTo = array_key_exists('return_to', $_GET)
        ? (is_string($_GET['return_to']) ? _stattic_connectors_page_target($_GET['return_to']) : null)
        : ($operation === 'connect' ? _stattic_connectors_referring_page($host) : null);
    if ($visitor === null && $operation === 'disconnect') {
        // A fetch, not a navigation: a sign-in redirect would be followed and
        // read as a receipt. A signed-out viewer has no account here to forget.
        _stattic_problem_response(401, 'sign_in_required', 'Sign in to disconnect your account.', [
            'signInUrl' => _stattic_connectors_sign_in_url($serving, _stattic_sign_in_return(_stattic_connectors_referring_page($host) ?? '/')),
        ], STATTIC_CONNECTORS_RESPONSE_HEADERS);
    }
    if ($visitor === null) {
        // Back to connect on the current route, whichever spelling the page
        // used; an expired callback starts over there. The sign-in's ladder
        // (`_stattic_sign_in_return`) keeps the page as far as it can carry
        // it, and Connect itself is never dropped.
        $connect = STATTIC_CONNECTORS_PATH_PREFIX . $role . '/connect';
        if ($operation === 'connect' && $returnTo !== null) {
            $connect .= '?return_to=' . rawurlencode($returnTo);
        }
        _stattic_access_redirect(_stattic_connectors_sign_in_url($serving, _stattic_sign_in_return($connect)), 302, STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE, true);
    }
    $payload = ['role' => $role, 'visitorSubject' => $visitor['subject']];
    if (is_string($visitor['proof'] ?? null) && $visitor['proof'] !== '') {
        $payload['visitorProof'] = $visitor['proof'];
    }
    if ($operation === 'connect') {
        $payload['origin'] = 'https://' . _stattic_canonicalize_host($host);
        $payload['returnTo'] = $returnTo ?? '/';
    } elseif ($operation === 'callback') {
        if (!is_string($_GET['code'] ?? null) || !is_string($_GET['state'] ?? null)) {
            _stattic_connectors_refuse(400, 'connector_authorization_cancelled', 'The account was not connected. Close this window and try again.');
        }
        $payload['code'] = $_GET['code'];
        $payload['state'] = $_GET['state'];
    }
    $action = match ($operation) { 'connect' => 'start', 'callback' => 'complete', default => 'revoke' };
    $result = _stattic_connectors_post($apiUrl . '/v1/runtime/connectors/visitor-connections/' . $action, $token, $payload, 30, $serving);
    $answer = json_decode($result['body'], true);
    if ($result['error'] === null && $result['status'] >= 400 && $result['status'] < 500 && $result['status'] !== 401 && is_string($answer['code'] ?? null)) {
        // The control plane's verdict with its code, as on a call: an expired
        // sign-in or an unusable role is not an outage.
        _stattic_connectors_refuse($result['status'], $answer['code'], is_string($answer['detail'] ?? null) ? $answer['detail'] : '');
    }
    if (!$result['ok']) {
        _stattic_connectors_refuse(502, 'connector_authorization_failed', 'The account could not be connected. Close this window and try again.');
    }
    $data = is_array($answer) ? ($answer['data'] ?? null) : null;
    if ($operation === 'connect') {
        $authorizeUrl = is_array($data) ? ($data['authorizeUrl'] ?? null) : null;
        if (!is_string($authorizeUrl) || parse_url($authorizeUrl, PHP_URL_SCHEME) !== 'https') {
            _stattic_connectors_refuse(502, 'connector_authorization_failed', 'The sign-in page is unavailable.');
        }
        _stattic_access_redirect($authorizeUrl, 302, STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE);
    }
    if ($operation === 'disconnect') {
        _stattic_connectors_send(['data' => null]);
    }
    $returned = is_array($data) && is_string($data['returnTo'] ?? null) ? parse_url($data['returnTo']) : null;
    $returnPath = is_array($returned) ? (string) ($returned['path'] ?? '') : '';
    $returnQuery = is_array($returned) ? (string) ($returned['query'] ?? '') : '';
    $returnFragment = is_array($returned) ? (string) ($returned['fragment'] ?? '') : '';
    $location = $origin . (_stattic_connectors_page_target(
        $returnPath . ($returnQuery !== '' ? '?' . $returnQuery : '') . ($returnFragment !== '' ? '#' . $returnFragment : '')
    ) ?? '/');
    $nonce = base64_encode(random_bytes(18));
    $json = static fn (mixed $value): string => (string) json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
    $html = '<!doctype html><html><meta charset="utf-8"><title>Account connected</title><p>Account connected. You can close this window.</p>'
        . '<script nonce="' . $nonce . '">if(window.opener){window.opener.postMessage(' . $json(['type' => 'spacefast:connector-connected', 'role' => $role]) . ',' . $json($origin) . ');window.close();}else{location.replace(' . $json($location) . ');}</script></html>';
    _stattic_response_send(200, $html, 'text/html; charset=utf-8', [
        'Cache-Control' => STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE,
        'Referrer-Policy' => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-" . $nonce . "'; base-uri 'none'; frame-ancestors 'none'",
    ]);
}
