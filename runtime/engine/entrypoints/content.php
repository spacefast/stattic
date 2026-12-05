<?php
declare(strict_types=1);

$engineRoot = dirname(__DIR__);
require_once $engineRoot . '/shared/bootstrap-config.php';
require_once $engineRoot . '/shared/context.php';
require_once $engineRoot . '/shared/content-admin.php';
require_once $engineRoot . '/shared/content-principal.php';
require_once $engineRoot . '/shared/content-request.php';
require_once $engineRoot . '/shared/native-process.php';
require_once $engineRoot . '/shared/storage.php';
require_once $engineRoot . '/admin/auth.php';

_stattic_emit_runtime_identity();

const SPACEFAST_CONTENT_REQUEST_MAX_BYTES = 40 * 1024 * 1024;
const SPACEFAST_DESIGN_UPLOAD_REQUEST_MAX_BYTES = 128 * 1024 * 1024;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['POST', 'PUT'], true)) {
    _stattic_method_not_allowed('POST, PUT', [
        'code' => 'content_method_not_allowed',
        'message' => 'The content endpoint accepts POST requests or PUT for design asset uploads.',
    ]);
}

$privateRoot = _stattic_runtime_install_root($engineRoot) . '/storage';
// Bind the lazy private root before JWT verification: the verifier resolves
// SPACEFAST_RUNTIME_INSTANCE_ID from `<privateRoot>/config.php` through this global.
_stattic_access_private_root($privateRoot);
if (!is_dir($privateRoot)) {
    _stattic_problem_response(503, 'runtime_undeployed', 'Runtime storage is not provisioned on this site.');
}

$claims = null;
// PUT is exclusively the asset-upload lane. Verify its action-scoped token
// before granting its larger memory and body budgets, and consume its jti once.
if ($method === 'PUT') {
    $claims = _stattic_runtime_require_management_jwt($privateRoot, 'content.design-system.mutate');
    // Asset transfers hold both the base64 envelope and decoded bytes in memory.
    $memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));
    if ($memoryLimit > 0 && $memoryLimit < 512 * 1024 * 1024) ini_set('memory_limit', '512M');
}

$rawBody = _stattic_bounded_request_body($method === 'PUT'
    ? SPACEFAST_DESIGN_UPLOAD_REQUEST_MAX_BYTES
    : SPACEFAST_CONTENT_REQUEST_MAX_BYTES);
if ($rawBody === null) {
    _stattic_problem_response(413, 'content_request_too_large', 'The content request exceeds its byte limit.');
}
$request = json_decode($rawBody, true);
if (!is_array($request)) {
    _stattic_problem_response(400, 'content_request_invalid', 'The content request must be a JSON object.');
}
// Only design uploads need the larger base64 envelope. Other lanes retain their limit.
if (($request['operation'] ?? '') !== 'design-system.mutate' && strlen($rawBody) > 25165824) {
    _stattic_problem_response(413, 'content_request_too_large', 'The content request exceeds 24 MiB.');
}
// Never trust a caller-supplied internal raw-body slot; re-encode from the
// non-associative parse so empty JSON objects ({}) stay objects rather than [].
unset($request['_raw_body_json']);
if (
    in_array($request['operation'] ?? '', ['rest.request', 'knowledge.request'], true)
    && array_key_exists('body', $request)
    && $request['body'] !== null
) {
    $rawObject = json_decode($rawBody, false);
    if ($rawObject instanceof stdClass && property_exists($rawObject, 'body') && $rawObject->body instanceof stdClass) {
        $encodedBody = json_encode($rawObject->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($encodedBody)) {
            $request['_raw_body_json'] = $encodedBody;
        }
    }
}
unset($rawBody);
// A PUT file transfer avoids PHP's pre-handler post_max_size gate; only this upload lane accepts it.
if ($method === 'PUT' && (($request['operation'] ?? '') !== 'design-system.mutate' || ($request['action'] ?? '') !== 'upload')) {
    _stattic_method_not_allowed('POST', ['code' => 'content_method_not_allowed', 'message' => 'Use POST for this content operation.']);
}

$operation = _stattic_content_management_action($request);
if ($operation === false) {
    _stattic_problem_response(400, 'content_operation_invalid', 'The content operation is not supported.');
}

$needsAuthorization = in_array($operation, ['content.authorization.apply', 'content.admin.launch'], true);
$requestedAuthorization = $needsAuthorization
    ? _stattic_content_admin_authorization($request['authorization'] ?? null)
    : null;
if ($needsAuthorization && $requestedAuthorization === null) {
    _stattic_problem_response(422, 'content_authorization_invalid', 'The content authorization is invalid.');
}
$claims ??= _stattic_runtime_require_management_jwt(
    $privateRoot,
    $operation,
    $requestedAuthorization === null ? [] : ['space_id' => $requestedAuthorization['space_id']]
);
$spaceId = (string) ($requestedAuthorization['space_id'] ?? $claims['space_id'] ?? '');
if (!_stattic_id_valid($spaceId)) {
    _stattic_problem_response(403, 'content_space_scope_invalid', 'Content management requires a Space-scoped token.');
}
$GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] = $spaceId;
$GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'] = $privateRoot;
if (isset($request['publicOrigin'])) {
    $publicOrigin = _stattic_content_admin_frame_origin($request['publicOrigin']);
    if ($publicOrigin === null) {
        _stattic_problem_response(400, 'content_public_origin_invalid', 'A valid public origin is required.');
    }
    $GLOBALS['SPACEFAST_CONTENT_PUBLIC_ORIGIN'] = $publicOrigin;
}
$host = _stattic_normalize_host_authority((string) ($_SERVER['HTTP_HOST'] ?? ''));
// The principal assertion carries the acting identity for operations performed
// on behalf of a person; the operation table says which those are.
$principalGated = STATTIC_CONTENT_OPERATIONS[$request['operation']];
$GLOBALS['SPACEFAST_CONTENT_SYSTEM_OPERATION'] = !$principalGated;
$principal = _stattic_content_principal_assertion(
    $request['principal'] ?? null,
    $spaceId,
    // The principal audience is an origin, including a development port.
    (string) ($_SERVER['HTTP_HOST'] ?? '')
);
if (
    $principalGated
    && (
        $principal === null
        || (
            $requestedAuthorization !== null
            && $principal['access_generation'] !== $requestedAuthorization['access_generation']
        )
    )
) {
    _stattic_problem_response(403, 'content_principal_invalid', 'The content principal assertion is invalid or expired.');
}
if ($principal !== null) {
    $GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'] = $principal;
}
// Raise only the authorized asset download, before WordPress builds its JSON response.
if ($operation === 'content.design-system.read' && isset($request['attachmentId'])) {
    $memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));
    if ($memoryLimit > 0 && $memoryLimit < 512 * 1024 * 1024) ini_set('memory_limit', '512M');
}
// The role is the control plane's Grant decision, re-derived for this one
// request and never read back from WordPress. The management JWT above
// already decided WHETHER this operation may run; the role only shapes
// what WordPress lets it touch while it runs.
$wordpressRole = $principal === null ? null : ($principal['wordpress_role'] ?? null);
$GLOBALS['SPACEFAST_CONTENT_WORDPRESS_ROLE'] = $wordpressRole;
// This authority arrives only on the dedicated management-JWT operation.
// Browser REST and the generic content bridge cannot supply it.
if (in_array($operation, ['content.knowledge.request', 'content.design-system.mutate', 'content.design-system.read'], true)) {
    $GLOBALS['SPACEFAST_KNOWLEDGE_AUTHORITY'] = $request['knowledgeAuthority'] ?? null;
}
if ($operation === 'content.authorization.apply') {
    $authorization = _stattic_content_admin_apply_authorization($privateRoot, $requestedAuthorization);
    _stattic_content_admin_authorization_outage($authorization);
    if (!is_array($authorization)) {
        _stattic_problem_response(422, 'content_authorization_invalid', 'The content authorization could not be applied.');
    }
    _stattic_json_response(200, [
        'spaceId' => $authorization['space_id'],
        'accessGeneration' => $authorization['access_generation'],
    ], 'application/json', ['Cache-Control' => 'private, no-store']);
}
if ($operation === 'content.admin.launch') {
    $frameOrigin = _stattic_content_admin_frame_origin($request['frameOrigin'] ?? null);
    $publicOrigin = _stattic_content_admin_frame_origin($request['publicOrigin'] ?? null);
    $authorization = _stattic_content_admin_apply_authorization(
        $privateRoot,
        $requestedAuthorization
    );
    _stattic_content_admin_authorization_outage($authorization);
    $access = _stattic_content_admin_access($request['access'] ?? null);
    // The editor frame is for humans holding a WordPress role: a service
    // actor, or anyone whose Grants earn no role, gets no ticket.
    $ticket = $frameOrigin === null
        || $publicOrigin === null
        || $requestedAuthorization === null
        || $authorization === null
        || $authorization !== $requestedAuthorization
        || ($principal['kind'] ?? null) !== 'user'
        || !is_string($wordpressRole)
        || $access === null
        ? null
        : _stattic_content_admin_mint_ticket(
            $privateRoot,
            $host,
            $principal,
            $authorization,
            $wordpressRole,
            $frameOrigin,
            $access,
            $publicOrigin
        );
    if ($ticket === null) {
        _stattic_problem_response(422, 'content_admin_launch_invalid', 'The content editor session could not be created.');
    }
    _stattic_json_response(200, [
        'path' => '/__spacefast/content-admin.php?ticket=' . rawurlencode($ticket['token']),
        'expiresAt' => gmdate('Y-m-d\\TH:i:s\\Z', $ticket['expires_at']),
    ], 'application/json', ['Cache-Control' => 'private, no-store']);
}
// Transport, not payload: the kernel is handed the content request, and reads
// who is asking from the globals this entrypoint already established.
unset($request['managed'], $request['principal']);

$publicRoot = dirname(_stattic_runtime_install_root($engineRoot));
$wpLoad = $publicRoot . '/wp-load.php';
if (!is_file($wpLoad)) {
    _stattic_problem_response(503, 'content_wordpress_unavailable', 'The Space content service is not ready.');
}

if (!defined('DISALLOW_FILE_EDIT')) {
    define('DISALLOW_FILE_EDIT', true);
}
if (!defined('DISALLOW_FILE_MODS')) {
    define('DISALLOW_FILE_MODS', true);
}

// Space Users management on a Zero v2 Space reads and writes the Space's own
// tables: bind its current version first, as the REST door and the worker do.
// Every other content operation keeps the content kernel on the site tables.
require_once $engineRoot . '/deprecated/zero-v2/zero-v2.php';
$zeroUsers = ($request['operation'] ?? null) === 'rest.request' && is_string($request['path'] ?? null)
    && preg_match('#\A/wp-abilities/v1/abilities/zero/wp-users-(?:account-list|account-get|sessions-list|sessions-revoke|suspend|deletion-complete)/run(?:\?|\z)#', $request['path']) === 1;
$zeroOverlay = _stattic_zero_v2_space_overlay($privateRoot, $spaceId);
$generation = _stattic_zero_generation($zeroOverlay);
$typedPress = in_array($generation, ['v2', 'tp_v1', 'spacepress'], true);
$zeroUsers = $zeroUsers && $generation === 'v2';
// On a SpacePress / TypedPress Space, a named WordPress ability runs inside
// the selected app (with the Spacefast plugin), so the control plane can call
// the app's abilities and `spacefast/runtime-report`. On a SpacePress Space,
// `/spacepress/v1` always targets the selected SpacePress app; `/wp/v2` stays
// on the site's content kernel by default so `content-admin.tsx` and released
// CLI/API clients keep their existing behavior, and targets the SpacePress app
// only when the request explicitly passes `target: "spacepress"`. The Space
// Users lane above keeps its own account rules.
$tpAbility = null;
$spacepressRest = false;
if ($typedPress && !$zeroUsers && ($request['operation'] ?? null) === 'rest.request') {
    require_once $engineRoot . '/wordpress/typedpress.php';
    $tpAbility = spacefast_tp_bridge_ability($request['path'] ?? null);
    if ($tpAbility !== null) {
        $GLOBALS['SPACEFAST_TP_BRIDGE_ABILITY'] = $tpAbility;
    } elseif ($generation === 'spacepress' && is_string($request['path'] ?? null)) {
        $isSpacepressNamespace = preg_match('#\A/spacepress/v1(?:/|\?|\z)#', $request['path']) === 1;
        $isOptedInWpV2 = ($request['target'] ?? null) === 'spacepress'
            && preg_match('#\A/wp/v2(?:/|\?|\z)#', $request['path']) === 1;
        if ($isSpacepressNamespace || $isOptedInWpV2) {
            $spacepressRest = true;
        }
    }
}
if ($zeroUsers) {
    // Wherever the accounts are: while this Space still has any on the site
    // tables, its owner manages them there, on the content kernel's path, as
    // before Zero v2, with Users on or off.
    require_once $engineRoot . '/shared/space-users-site.php';
    $siteAccounts = _stattic_space_users_site_accounts($privateRoot, $spaceId);
    if ($siteAccounts === null) {
        _stattic_problem_response(503, 'content_zero_version_unavailable', 'The Space content service is not ready.');
    }
    $zeroUsers = !$siteAccounts;
}
$selectedSpacepressRest = $tpAbility !== null || $spacepressRest;
if ($zeroUsers || $selectedSpacepressRest) {
    // An ability or SpacePress REST call runs the live route's version: the last
    // initialized build (zero-v2-current.json) may be a preview finalized after
    // the live one, or the build a route rollback just left. The Users lane keeps
    // reading the last initialized build, as on main.
    if ($selectedSpacepressRest) {
        $zeroVersion = $zeroOverlay['versions']['production'] ?? null;
        if (is_string($zeroVersion) && _stattic_id_valid($zeroVersion)
            && _stattic_zero_generation_refusal(_stattic_version_root($privateRoot, $spaceId, $zeroVersion), $zeroOverlay) !== null) {
            $zeroVersion = null;
        }
    } else {
        $zeroCurrent = _stattic_runtime_read_json($privateRoot . '/spaces/' . $spaceId . '/zero-v2-current.json');
        $zeroVersion = is_array($zeroCurrent) ? ($zeroCurrent['version_id'] ?? null) : null;
    }
    $selectedApp = false;
    if (is_string($zeroVersion) && _stattic_id_valid($zeroVersion)) {
        if ($selectedSpacepressRest) {
            require_once $engineRoot . '/shared/spacepress.php';
            $selectedApp = _stattic_spacepress_select($privateRoot, $spaceId, $zeroVersion, $zeroOverlay);
        }
        if (!$selectedApp && !$spacepressRest) {
            $selectedApp = _stattic_zero_v2_select($privateRoot, $spaceId, $zeroVersion, $zeroOverlay);
        }
    }
    if (!$selectedApp) {
        _stattic_problem_response(503, 'content_zero_version_unavailable', 'The Space content service is not ready.');
    }
    if ($zeroUsers) $GLOBALS['SPACEFAST_ZERO_V2_USERS_MANAGEMENT'] = true;
    if ($spacepressRest) $GLOBALS['SPACEFAST_CONTENT_REST_BRIDGE'] = true;
}
require $wpLoad;
if ($zeroUsers || $selectedSpacepressRest) {
    // The content kernel's REST serializer and its error type; a v2 binding loads no kernel.
    require_once $engineRoot . '/wordpress/content-error.php';
    require_once $engineRoot . '/wordpress/content-admin-api.php';
}
$handle = $zeroUsers || $selectedSpacepressRest ? 'spacefast_content_rest_dispatch' : 'spacefast_content_handle_request';
if (!function_exists($handle)) {
    _stattic_problem_response(503, 'content_kernel_unavailable', 'The Space content kernel is not ready.');
}

try {
    $result = $handle($request);
} catch (Spacefast_Content_Error $error) {
    _stattic_problem_response($error->status, $error->codeName, $error->getMessage());
} catch (Spacefast_Content_Conflict $conflict) {
    // A Markdown conflict is the one failure whose body the caller has to read:
    // it carries the three representations needed to show the diff.
    _stattic_problem_response(
        $conflict->status,
        $conflict->codeName,
        $conflict->getMessage(),
        ['details' => $conflict->details()]
    );
} catch (Throwable $error) {
    $correlationId = bin2hex(random_bytes(8));
    error_log(sprintf(
        'spacefast content uncaught %s [%s]%s: %s',
        get_debug_type($error),
        $correlationId,
        _stattic_runtime_management_log_suffix(),
        $error->getMessage()
    ));
    _stattic_problem_response(
        500,
        'content_internal_error',
        'The content service hit an unexpected error.',
        ['details' => ['correlation_id' => $correlationId]]
    );
}

_stattic_json_response(200, $result, 'application/json', ['Cache-Control' => 'private, no-store']);
