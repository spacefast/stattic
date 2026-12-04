<?php
declare(strict_types=1);

// The visitor serve path (contracts §6, §15, §16): pointer -> host shard ->
// overlay -> access -> version root -> response table -> entry -> send.
//
// Nginx owns validators and ranges after an X-Accel handoff. When no server
// consumes that handoff, PHP answers single byte ranges and ETag conditionals.
// This lane has no Last-Modified validator; date-based If-Range falls back to
// the complete representation.

require_once __DIR__ . '/../shared/artifacts.php';
require_once __DIR__ . '/../shared/server-file.php';
require_once __DIR__ . '/../shared/cache-policy.php';
require_once __DIR__ . '/../shared/byte-range.php';
require_once __DIR__ . '/../shared/html-insert.php';

// The visitor lane's entry, called by init.php and cli-invoke.php.
function _sf_serve_fast(
    string $privateRoot,
    string $requestMethod,
    string $requestUri,
    string $requestPath,
    string $requestHost
): void {
    _sf_load_generated_config($privateRoot);
    _stattic_serve_request($privateRoot, $requestMethod, $requestUri, $requestPath, $requestHost);
    // The lane returns for exactly one request shape: a WordPress page deferred
    // to the document root's front controller (content-page.php). Every other
    // outcome has already exited, so returning here would be a silent empty 200.
    if (empty($GLOBALS['SPACEFAST_RUNTIME_DEFERRED_REQUEST'])) {
        exit;
    }
}

function _sf_load_generated_config(string $privateRoot): void
{
    static $attempted = false;
    if ($attempted) {
        return;
    }
    $attempted = true;
    $path = $privateRoot . '/config.generated.php';
    if (is_file($path)) {
        require_once $path;
    }
}

const STATTIC_PRIVATE_FILE_ALIAS_SUFFIX = ';sf-private';
const STATTIC_ICON_FILE_ALIAS_SUFFIX = ';sf-icon';

function _stattic_icon_file_alias_source(string $path): string|false|null
{
    // The provider owns only these root icon paths. Resolve their reserved
    // suffix before the ordinary access/response lookup, never as a file read.
    if (!str_contains($path, STATTIC_ICON_FILE_ALIAS_SUFFIX)) {
        return null;
    }
    if (!str_ends_with($path, STATTIC_ICON_FILE_ALIAS_SUFFIX)) {
        return false;
    }
    $source = substr($path, 0, -strlen(STATTIC_ICON_FILE_ALIAS_SUFFIX));
    if (
        _stattic_canonical_request_path($source) !== $source
        || !preg_match('~\A/(?:favicon\.ico|apple-touch-icon(?:-[^/;]*)?\.png)\z~D', $source)
    ) {
        return false;
    }
    return $source;
}

function _stattic_private_file_alias_source(string $path): string|false|null
{
    if (!str_contains($path, STATTIC_PRIVATE_FILE_ALIAS_SUFFIX)) {
        return null;
    }
    if (!str_ends_with($path, STATTIC_PRIVATE_FILE_ALIAS_SUFFIX)) {
        return false;
    }
    $source = substr($path, 0, -strlen(STATTIC_PRIVATE_FILE_ALIAS_SUFFIX));
    $canonical = _stattic_canonical_request_path($source);
    if (
        $canonical === null
        || $canonical !== $source
        || str_starts_with($source, '/__stattic/')
        || str_starts_with($source, '/__spacefast/')
    ) {
        return false;
    }
    return $source;
}

function _stattic_private_file_alias_not_found(): never
{
    _stattic_send_response_headers(['cache-control' => STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE]);
    http_response_code(404);
    exit;
}

function _stattic_private_file_alias_redirect(string $sourcePath): never
{
    $query = _stattic_strip_access_query_token((string) ($_SERVER['QUERY_STRING'] ?? ''));
    // Matchers use decoded paths; Location must encode each segment again.
    $location = implode('/', array_map('rawurlencode', explode('/', $sourcePath))) . STATTIC_PRIVATE_FILE_ALIAS_SUFFIX
        . ($query === '' ? '' : '?' . $query);
    _stattic_send_response_headers([
        'cache-control' => STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE,
        'referrer-policy' => 'no-referrer',
    ]);
    header('Location: ' . $location, true, 307);
    exit;
}

// A terminal host action normally needs no Space bytes. Partner presentation is
// the narrow exception: when the retained Space pointer and overlay are still
// readable, expose only the already-compiled serving projection to the page
// renderer. Failure stays on the platform fallback and never weakens the action.
function _stattic_prime_platform_page_serving(string $privateRoot, array $hostEntry, array $action): void
{
    if (($action['page_id'] ?? null) === 'tombstone-csam') {
        return;
    }
    $spaceId = is_string($action['space_id'] ?? null) ? $action['space_id'] : '';
    if ($spaceId === '') {
        return;
    }
    $spaceRead = _sf_pointer_read('platform-page-space:' . $spaceId, $privateRoot . '/spaces/' . $spaceId . '/space.json');
    if (!is_array($spaceRead['value'] ?? null)) {
        return;
    }
    $overlay = _stattic_v4_overlay($privateRoot, $spaceId, $spaceRead['value']);
    if (!is_array($overlay)) {
        return;
    }
    $versionId = _stattic_v4_version_for_host($hostEntry, $overlay);
    if (!is_string($versionId) || $versionId === '') {
        return;
    }
    $GLOBALS['SPACEFAST_PAGE_SERVING'] = _stattic_v4_legacy_serving(
        $spaceId,
        $versionId,
        $hostEntry,
        $overlay
    );
}

function _stattic_serve_request(string $privateRoot, string $requestMethod, string $requestUri, string $requestPath, string $requestHost): void
{
    _stattic_visitor_lane_begin($privateRoot);

    $originalRequestUri = $requestUri;
    $originalRequestPath = $requestPath;

    // Authorized by its own control-plane-signed token and resolves no route, so
    // it answers before route, host and overlay resolution: a first publish has
    // no routes/current.json yet, and this gate is how finalize reads the
    // accepted source bytes that create that pointer.
    // Dispatch case-folded spellings to the token gate too. Its exact path
    // parser rejects aliases before they can reach authored routes.
    if (str_starts_with(strtolower($originalRequestPath), '/__stattic/blob/')) {
        require_once __DIR__ . '/../entrypoints/blob.php';
        _stattic_blob_gate_serve($privateRoot, $requestMethod, $originalRequestPath);
    }

    // ---- route pointer + host shard + space overlay ----------------------
    // `unavailable` is a failed read of an EXISTING pointer, never `undeployed`:
    // that page is a deployment claim, and a transient I/O failure must not
    // impersonate one (the "Waiting for launch" incident).
    $routesResult = _stattic_v4_read_routes_pointer($privateRoot);
    switch ($routesResult['kind']) {
        case 'unavailable':
            _stattic_render_runtime_unavailable_lazy($routesResult['code']);
        case 'undeployed':
            _stattic_render_platform_action(_stattic_undeployed_action());
        case 'schema_mismatch':
            _stattic_render_runtime_invariant_error_lazy(
                'artifact-schema-mismatch',
                'Runtime ' . $routesResult['what'] . ' schema does not match this runtime.'
            );
        case 'present':
            break;
    }

    $resolved = _stattic_v4_resolve_host($privateRoot, $requestHost, $routesResult['routes']);
    $functionsMachineRoute = (_stattic_control_path_row($originalRequestPath)['stage'] ?? null) === 'functions';
    switch ($resolved['kind']) {
        case 'unavailable':
            _stattic_render_runtime_unavailable_lazy($resolved['code']);
        case 'schema_mismatch':
            _stattic_render_runtime_invariant_error_lazy(
                'artifact-schema-mismatch',
                'Runtime ' . $resolved['what'] . ' schema does not match this runtime.'
            );
        case 'undeployed':
            _stattic_render_platform_action(_stattic_undeployed_action());
        case 'platform_action':
            $hostAction = $resolved['action'];
            // Normalize CSAM tombstones to the undeployed terminal before
            // presentation lookup or method checks so rejected methods match
            // an unknown host in status, body, and headers with zero Space I/O.
            if (($hostAction['page_id'] ?? null) === 'tombstone-csam') {
                _stattic_render_platform_action(_stattic_undeployed_action());
            }
            _stattic_prime_platform_page_serving($privateRoot, $resolved['host_entry'], $hostAction);
            if (!_stattic_action_allows_method($hostAction, $requestMethod)) {
                _stattic_render_method_not_allowed_lazy();
            }
            _stattic_render_platform_action($hostAction);
        case 'denied':
            // Fail closed: an absent/invalid overlay, or one fenced mid-mutation
            // toward a stronger state, is a denial, never an open space.
            _stattic_v4_render_forbidden('denied', 'access_denied', 'This page is private.');
        case 'pending':
            if ($functionsMachineRoute) {
                _stattic_opaque_not_found();
            }
            _stattic_render_runtime_unavailable_lazy('version_finalize_pending');
        case 'resolved':
            break;
    }
    $hostEntry = $resolved['host_entry'];
    $hostRoutes = $resolved['host_routes'];
    $spaceId = $resolved['space_id'];
    $overlay = $resolved['overlay'];
    $open = $resolved['open'];
    $versionId = $resolved['version_id'];
    $hostVersionId = $versionId;

    // A protected provider-extension asset changes its final client URL before
    // X-Accel. The alias is reserved, resolves the original path, and re-runs
    // the full access check on every request.
    $privateFileAliasSource = _stattic_private_file_alias_source($requestPath);
    if ($privateFileAliasSource === false) {
        _stattic_private_file_alias_not_found();
    }
    $privateFileAlias = is_string($privateFileAliasSource);
    $iconFileAliasSource = _stattic_icon_file_alias_source($requestPath);
    if ($iconFileAliasSource === false) {
        _stattic_private_file_alias_not_found();
    }
    $aliasSource = $privateFileAlias ? $privateFileAliasSource : $iconFileAliasSource;
    if (is_string($aliasSource)) {
        $requestPath = $aliasSource;
        $originalRequestPath = $aliasSource;
        $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
        $requestUri = $requestPath . ($query === '' ? '' : '?' . $query);
        $originalRequestUri = $requestUri;
    }

    $serving = _stattic_v4_legacy_serving($spaceId, $versionId, $hostEntry, $overlay);
    $GLOBALS['SPACEFAST_PAGE_SERVING'] = $serving;

    // A redirect host (`www.acme.com` -> `acme.com`) sends its visitor on
    // before any navigation lane starts here: a sign-in begun on the redirect
    // host would bind its cookies and callback to the host the visitor is
    // about to leave. The callback itself never redirects; its code is bound
    // to the host it was issued for.
    if (in_array(_stattic_control_path_entry_handler($requestPath), STATTIC_REDIRECT_FIRST_HANDLERS, true)) {
        $redirectFirst = _stattic_v4_match_host_route($hostRoutes, $requestPath, $requestMethod);
        $redirectAction = is_array($redirectFirst) ? _stattic_matched_host_route_action($redirectFirst) : null;
        if (is_array($redirectAction) && ($redirectAction['action'] ?? null) === 'redirect'
            && (string) ($redirectFirst['location'] ?? '') === '/') {
            _stattic_send_route_redirect($redirectAction, (string) ($redirectFirst['_remainder'] ?? '/'), true);
        }
    }
    // Must stay before route response headers are emitted: these exchange
    // responses own their headers.
    _stattic_dispatch_control_path($serving, $requestPath, $requestHost, $privateRoot);
    if (in_array(rtrim($requestPath, '/'), ['/sell/return', '/sell/cancel'], true)) {
        header('Referrer-Policy: no-referrer', true);
        header('X-Robots-Tag: noindex, nofollow', true);
        _stattic_access_private_cache_flag(true);
    }

    if (!empty($hostEntry['noindex'])) {
        header('X-Robots-Tag: noindex, nofollow', false);
    }
    $tagPreviewToken = _stattic_spacefast_tag_preview_token($requestMethod);

    // The Allow union of every lane that declined this request for its METHOD
    // alone (a static entry, a Zero pattern, a Functions route at other verbs).
    // A non-empty union at the end of the ladder is a 405 naming it, never a
    // fall-through to the 404 tail: the path demonstrably exists.
    $GLOBALS['SPACEFAST_METHOD_DECLINED_ALLOW'] = [];
    $canonicalStorageRequest = ($requestPath === STATTIC_STORAGE_PATH || str_starts_with($requestPath, STATTIC_STORAGE_PATH . '/'))
        && !str_starts_with($requestPath, STATTIC_STORAGE_PUBLIC_URL_PREFIX);
    $legacyStorageRequest = $requestPath === STATTIC_STORAGE_LEGACY_PATH
        || str_starts_with($requestPath, STATTIC_STORAGE_LEGACY_PATH . '/');
    $storageRequest = $canonicalStorageRequest || $legacyStorageRequest;

    // ---- host-level routes (mounts, sub-path redirects and proxies) ------
    // Machine lanes are exempt from visitor edge fences. Keep their original
    // path and host version: a mount or proxy must not turn an unsigned machine
    // request into customer content before its own credential check runs.
    $matchedRoute = $functionsMachineRoute
        ? null
        : _stattic_v4_match_host_route($hostRoutes, $requestPath, $requestMethod);
    if (is_array($matchedRoute)) {
        $action = _stattic_matched_host_route_action($matchedRoute);
        if (!_stattic_action_allows_method($action, $requestMethod)) {
            _stattic_render_method_not_allowed_lazy();
        }
        $kind = $action['action'] ?? null;
        if ($kind === 'redirect') {
            _stattic_send_route_redirect(
                $action,
                (string) ($matchedRoute['_remainder'] ?? '/'),
                _stattic_v4_route_redirect_private($open, $serving, $requestHost, $requestPath)
            );
        }
        if ($kind === 'robots_txt') {
            // Platform crawl policy contains no customer bytes or access state.
            // mShots must read its specific allowance before opening the signed
            // immutable-version URL.
            _stattic_render_platform_action($action, false);
        }
        if ($kind === 'platform_error' || $kind === 'tombstone') {
            _stattic_render_platform_action($action, !$open, $open);
        }
        if ($kind === 'proxy') {
            _stattic_enforce_access_for_proxy($serving, $requestHost, $originalRequestPath, $originalRequestUri);
            if ($versionId !== null) {
                $proxyRoot = _stattic_v4_version_root_artifact(
                    _stattic_version_root($privateRoot, $spaceId, $versionId)
                );
                $serving['inject'] = is_array($proxyRoot['inject'] ?? null) ? $proxyRoot['inject'] : null;
            }
            require_once __DIR__ . '/proxy.php';
            _stattic_proxy_request($action, (string) ($matchedRoute['_remainder'] ?? '/'), $serving);
        }
        if ($kind === 'serve') {
            $mounted = _stattic_v4_mount_target($matchedRoute, $action, $versionId);
            if ($mounted === null) {
                _stattic_v4_render_forbidden('invalid-path', 'invalid_path', "Access path is invalid.\n");
            }
            ['version_id' => $versionId, 'path' => $requestPath] = $mounted;
        }
    }

    if ($versionId === null) {
        if ($functionsMachineRoute) {
            _stattic_opaque_not_found();
        }
        _stattic_render_platform_action(_stattic_version_pending_action());
    }
    $versionDir = _stattic_version_root($privateRoot, $spaceId, $versionId);
    if ($versionId !== $hostVersionId && _stattic_version_finalize_state($versionDir) === 'pending') {
        _stattic_render_runtime_unavailable_lazy('version_finalize_pending');
    }
    $generation = is_string($serving['zero_generation'] ?? null) ? $serving['zero_generation'] : 'none';
    $hasSpacepressCompiled = is_file($versionDir . '/.spacepress-compiled/manifest.json');
    $hasZeroCompiled = is_file($versionDir . '/.zero-compiled/manifest.json');
    $isSpacepressVersion = false;
    $isSpacepressPreview = false;
    if ($hasSpacepressCompiled || $hasZeroCompiled) {
        require_once __DIR__ . '/../shared/spacepress.php';
        $isSpacepressVersion = _stattic_spacepress_version_manifest($versionDir) !== null;
        if ($isSpacepressVersion) {
            require_once __DIR__ . '/../shared/spacepress-preview.php';
            $isSpacepressPreview = _stattic_spacepress_is_preview($privateRoot, $spaceId, $versionId, $serving);
        }
        if ($isSpacepressVersion && !$isSpacepressPreview && in_array($generation, ['legacy_0_8', 'v2'], true)) {
            _stattic_problem_response(409, 'zero_generation_locked', 'This version belongs to a different runtime.');
        }
    }
    $hasLegacyZeroArtifacts = !$isSpacepressVersion && (
        $hasZeroCompiled
        || is_file($versionDir . '/zero/config.json')
        || is_file($versionDir . '/zero/routes.php')
        || is_file($versionDir . '/zero/capsule.json')
        || is_dir($versionDir . '/zero/actions')
        || is_file($versionDir . '/zero/endpoints-index.json')
        || is_file($versionDir . '/zero/runs-index.json')
    );
    if ($hasLegacyZeroArtifacts || (!$isSpacepressPreview && in_array($generation, ['legacy_0_8', 'v2'], true))) {
        require_once __DIR__ . '/../deprecated/legacy-serve.php';
        _stattic_legacy_serve_cordon($versionDir, $serving);
    }
    if (_stattic_released_cli_reads_version('root', $originalRequestPath)) {
        _stattic_emit_runtime_identity($versionId);
    }

    // A worker reading its own files through its assets binding (set by
    // functions-relay.php after the relay credential verified). The host must
    // resolve to exactly that worker's Space and version: the credential speaks
    // for one version's files, not for whatever another hostname serves.
    $assetsRequest = is_array($GLOBALS['SPACEFAST_FUNCTIONS_ASSETS_REQUEST'] ?? null)
        ? $GLOBALS['SPACEFAST_FUNCTIONS_ASSETS_REQUEST']
        : null;
    if ($assetsRequest !== null
        && (($assetsRequest['space_id'] ?? null) !== $spaceId || ($assetsRequest['version_id'] ?? null) !== $versionId)) {
        _stattic_opaque_not_found();
    }

    // ---- non-content lanes that must never resolve as content -----------
    if ($storageRequest) {
        require_once __DIR__ . '/storage.php';
        // A Functions binding carries its version-scoped machine grant rather
        // than a visitor session. Authenticate it here, then use the same
        // storage handler as a capsule request.
        if (_stattic_storage_function_request_authorized($privateRoot, $serving, $requestMethod)) {
            _stattic_dispatch_storage(
                $privateRoot,
                $serving,
                $requestHost,
                $requestPath,
                $requestMethod
            );
        }
    }
    if (str_starts_with($requestPath, '/' . STATTIC_FUNCTIONS_BUNDLE_PREFIX)) {
        require_once __DIR__ . '/functions-artifacts.php';
        _stattic_artifact_serve($privateRoot, $spaceId, $requestPath, $requestMethod);
    }
    if ($requestPath === '/' . STATTIC_FUNCTIONS_RELAY_PATH || $requestPath === '/' . STATTIC_FUNCTIONS_LOGS_PATH) {
        require_once __DIR__ . '/functions-relay.php';
        if ($requestPath === '/' . STATTIC_FUNCTIONS_RELAY_PATH) {
            _stattic_functions_relay_serve($privateRoot, $spaceId, $requestMethod, $serving);
            return;
        }
        _stattic_functions_logs_serve($privateRoot, $spaceId, $requestMethod, $serving);
    }
    // Machine purge intake, on the purge credential the control plane minted
    // into this version's functions/config.json. Like the relay and log lanes
    // above, its own token authorizes it and it resolves no route, so it answers
    // before token redemption, access and content resolution.
    if ($requestPath === '/' . STATTIC_FUNCTIONS_PURGE_PATH) {
        require_once __DIR__ . '/functions-purge.php';
        _stattic_functions_purge_serve($privateRoot, $spaceId, $versionDir, $requestMethod);
    }
    // A case-folded control alias passes the front door classification
    // without naming a canonical transport. Never let it fall through to an
    // authored endpoint, table entry, or application shell.
    if ($functionsMachineRoute) {
        _stattic_opaque_not_found();
    }

    // `?__=` is redeemed HERE, before the response table is read, and the request
    // continues to the page it named. A top-level browser navigation takes one
    // hop to the clean URL once its cookie is set; every other caller gets the
    // page in this response, and the identity installed here is what the
    // enforcement below sees. The token declares its own
    // lane, see _stattic_access_query_token_classify.
    if (!$functionsMachineRoute && _stattic_access_query_token_present()) {
        require_once __DIR__ . '/access-rules.php';
        _stattic_access_apply_query_token(
            $serving,
            $requestHost,
            _stattic_spacefast_sdk_access_path($requestHost, $originalRequestPath)
        );
    }

    // ---- version root + response table ----------------------------------
    $root = _stattic_v4_version_root_artifact(
        $versionDir,
        is_string($hostEntry['route_name'] ?? null) ? $hostEntry['route_name'] : null
    );
    if ($root === null) {
        _stattic_render_platform_action(_stattic_version_pending_action());
    }

    // Null for a root compiled before it recorded the version's injection,
    // whose static pages all carry the baked SDK tag
    // (_stattic_static_page_sdk_tag).
    $serving['inject'] = is_array($root['inject'] ?? null) ? $root['inject'] : null;
    // What Spacefast adds to this version's responses, resolved once for the
    // version actually served: a page under a pinned mount follows its own
    // version. /__spacefast/sdk.js and t.js sit outside every sub-path mount,
    // so they follow the host's version (no control plane compiles sub-path
    // version mounts today).
    require_once __DIR__ . '/../shared/injection-plan.php';
    $serving['injection_plan'] = _stattic_injection_plan($serving, $versionId);
    $GLOBALS['SPACEFAST_PAGE_SERVING'] = $serving;

    // ---- dynamic residue rules ------------------------------------------
    // Rule ordering is the entry's to declare: an entry marked rules-first can be
    // preempted by a pattern redirect that sorts ahead of it, so its rules run
    // before it answers. An entry without the flag has already won first-match,
    // and a miss runs the rules because a rewrite may still find bytes.
    $rulesEntry = _stattic_v4_entry($versionDir, $root, STATTIC_RUNTIME_RESPONSE_KEY_RULES);
    $hasPages = is_file($versionDir . '/pages.php');
    if ($hasPages) {
        require_once __DIR__ . '/../shared/page-routes.php';
    }
    $entry = _stattic_v4_entry($versionDir, $root, $requestPath);
    if ($entry === null) {
        // Mixed-rollout fallback: builds targeting `/wp-content/uploads/a` are
        // answered directly by Nginx once finalized into uploads, and fall back
        // to the version's response table on boxes without a materialized tree.
        // Restrict to static non-HTML blobs and update `$requestPath` so
        // redirects, access grants, and `_headers` enforce both paths.
        $uploadsAssetPath = _stattic_v4_uploads_asset_fallback_path($requestPath);
        if ($uploadsAssetPath !== null) {
            $candidate = _stattic_v4_entry($versionDir, $root, $uploadsAssetPath);
            $contentType = is_array($candidate)
                ? strtolower((string) ($candidate[STATTIC_RUNTIME_RESPONSE_ENTRY_HEADERS]['content-type'] ?? ''))
                : '';
            if (
                is_array($candidate)
                && is_string($candidate[STATTIC_RUNTIME_RESPONSE_ENTRY_BLOB] ?? null)
                && !is_array($candidate[STATTIC_RUNTIME_RESPONSE_ENTRY_ACTION] ?? null)
                && ($candidate[STATTIC_RUNTIME_RESPONSE_ENTRY_STATUS] ?? 200) === 200
                && !str_starts_with($contentType, 'text/html')
            ) {
                $requestPath = $uploadsAssetPath;
                $entry = $candidate;
            }
        }
    }
    if ($entry === null) {
        // Live-link fallback: when an edge rewrite targets `/wp-content/uploads/c/...`
        // (e.g. `/` -> `/wp-content/uploads/c/index.html`) after `c` was unlinked
        // on private->public transition or rollback to a pruned version, resolve
        // the clean path in the live version's response table BEFORE redirects
        // and access enforcement so auth and headers always run.
        $uploadsLivePath = _stattic_v4_uploads_live_fallback_path($requestPath);
        if ($uploadsLivePath !== null) {
            $cleanLivePath = $uploadsLivePath === '/index.html'
                ? '/'
                : (str_ends_with($uploadsLivePath, '/index.html')
                    ? substr($uploadsLivePath, 0, -strlen('index.html'))
                    : $uploadsLivePath);
            $resolvedPath = $cleanLivePath;
            $candidate = _stattic_v4_entry($versionDir, $root, $cleanLivePath);
            if ($candidate === null && $cleanLivePath !== $uploadsLivePath) {
                $candidate = _stattic_v4_entry($versionDir, $root, $uploadsLivePath);
                $resolvedPath = $uploadsLivePath;
            }
            if (is_array($candidate)) {
                $requestPath = $resolvedPath;
                $entry = $candidate;
            }
        }
    }
    if ($entry === null && str_starts_with(strtolower($requestPath), STATTIC_ZERO_CANONICAL_NAMESPACE_PATH . '/')) {
        // Tables frozen before the /__zero cutover only know the legacy
        // spellings; a canonical control request folds onto them.
        require_once __DIR__ . '/../deprecated/legacy-serve.php';
        $zeroLegacyPath = _stattic_legacy_serve_zero_table_key($requestPath);
        if ($zeroLegacyPath !== null) {
            $entry = _stattic_v4_entry($versionDir, $root, $zeroLegacyPath);
        }
    }
    $conditionalRewrite = false;
    $conditionalCandidate = false;
    $conditionalVary = [];
    $routeStatus = 200;
    $rulesFirst = $entry === null
        || !empty($entry[STATTIC_RUNTIME_RESPONSE_ENTRY_RULES_FIRST]);
    $redirectRules = _stattic_v4_rule_section($rulesEntry, 'redirects');
    // Legacy `/storage` is shared: an exact authored read stays in content
    // routing, while every other request keeps its original path in the object
    // API. Canonical `/__spacefast/storage` is platform-reserved so authored
    // content never shadows it.
    $storageContentEntry = $legacyStorageRequest
        && is_array($entry)
        && in_array($requestMethod, ['GET', 'HEAD'], true);
    // Resolved once per request: whether the edge already answers this
    // version's placed rules for THIS host. Both rule lanes read the same
    // answer, so a redirect and a `_headers` rule can never disagree about
    // which side owns them.
    $edgeOwnsPlacedRules = _stattic_edge_owns_placed_rules(
        $serving,
        _stattic_v4_rule_placed_hostnames($rulesEntry),
        $requestHost
    );
    // The rules stage runs ahead of the control ladder below: a rewrite mutates
    // the path that ladder compares, and a redirect terminates here before the
    // ladder runs at all. So path reservation is honoured HERE too, not only at
    // the front door, from the one authority: the control table in context.php.
    // At serve time rather than at publish, because a route reserved by a later
    // engine release must hold for versions published before it existed. BOTH
    // paths, because a private-file alias and a mounted route each rewrite
    // $requestPath and the ladder below reads one or the other per handler.
    $reservedRoute = _stattic_path_is_reserved($requestPath)
        || _stattic_path_is_reserved($originalRequestPath)
        || ($storageRequest && !$storageContentEntry);
    if ($rulesFirst && $redirectRules !== null && !$reservedRoute) {
        require_once __DIR__ . '/redirects.php';
        // A rewrite yields to a published response or page at the path unless
        // forced; `$entry` is this path's table entry, already resolved above.
        $result = _stattic_apply_redirects(
            $redirectRules,
            $serving,
            static fn (string $candidate): bool => ($candidate === $requestPath
                ? $entry !== null
                : _stattic_v4_entry($versionDir, $root, $candidate) !== null)
                || ($hasPages && _stattic_page_resolve($versionDir, $candidate) !== null),
            $requestHost,
            $requestPath,
            $requestMethod,
            $edgeOwnsPlacedRules
        );
        $next = (string) $result['path'];
        if ($next !== $requestPath) {
            $canonical = _stattic_canonical_request_path($next);
            if ($canonical === null) {
                _stattic_v4_render_forbidden('invalid-path', 'invalid_path', "Access path is invalid.\n");
            }
            $requestPath = $canonical;
            $entry = _stattic_v4_entry($versionDir, $root, $requestPath);
        }
        $routeStatus = (int) $result['status'];
        $conditionalRewrite = !empty($result['conditional']);
        $conditionalCandidate = !empty($result['conditional_candidate']);
        $conditionalVary = is_array($result['conditional_vary'] ?? null)
            ? $result['conditional_vary']
            : [];
        if (array_key_exists('query', $result)) {
            $_SERVER['QUERY_STRING'] = (string) $result['query'];
            parse_str((string) $result['query'], $_GET);
            $requestUri = $requestPath . ((string) $result['query'] !== '' ? '?' . (string) $result['query'] : '');
        }
    }

    // ---- access ----------------------------------------------------------
    // The ONE protected-space enforcement call on the serve path; an open Space
    // loads no access code at all. BOTH paths are passed: a rewrite must not
    // launder a URL whose own Grants are narrower than the effective path's.
    // SpacePress Admin and its files run as a verified editor session instead,
    // the one a dashboard frame holds (shared/admin-embed.php).
    $editorSession = false;
    if ($isSpacepressVersion && $requestPath === $originalRequestPath) {
        require_once __DIR__ . '/../shared/admin-embed.php';
        $editorSession = _stattic_admin_embed_enter($privateRoot, $spaceId, $requestHost, _stattic_request_uri_path($originalRequestUri), $requestPath, $requestMethod);
    }
    if (!$open && !$editorSession) {
        require_once __DIR__ . '/access-rules.php';
        // The SDK, the collaboration manifest, its theme and the tracker the SDK
        // loads are subresources of the page that embedded them and own no
        // scope, so no path-scoped page Grant lists them. When the subresource
        // path itself is not already unconditionally admitted anonymously (for
        // example a site-wide `/` public grant), evaluate the same-origin
        // referring page's Grants instead and keep the response out of shared
        // caches because the edge keys on host+path+query and ignores Referer
        // and Sec-Fetch-Dest.
        $sdkPathPubliclyAdmitted = _stattic_spacefast_sdk_access_dests($requestPath) !== []
            && $originalRequestPath === $requestPath
            && _stattic_access_unfenced($serving, $requestHost, $requestPath)
            && _stattic_access_anonymous_admits($serving, $requestHost, $requestPath);
        $accessPath = _stattic_spacefast_sdk_access_dests($requestPath) !== []
            && $originalRequestPath === $requestPath
            && !$sdkPathPubliclyAdmitted
            ? _stattic_spacefast_sdk_access_path($requestHost, $requestPath)
            : $requestPath;
        _stattic_access_enforce_v4(
            $requestHost,
            $accessPath,
            $accessPath === $requestPath ? $originalRequestPath : $accessPath
        );
        if ($accessPath !== $requestPath) {
            _stattic_access_private_cache_flag(true);
        }
        _stattic_access_enforce_preview_terms($serving, $requestHost);
    }
    if (!($storageRequest && !$storageContentEntry)
        && _stattic_released_cli_reads_version('admitted', $originalRequestPath)) {
        _stattic_emit_runtime_identity($versionId);
    }
    $lowerRequestPath = strtolower($requestPath);
    if (
        $requestPath === STATTIC_ZERO_V2_REALTIME_PATH
        || $requestPath === STATTIC_ZERO_V2_CLIENT_PATH
        || $requestPath === STATTIC_ZERO_V2_CLIENT_TYPES_PATH
    ) {
        require_once __DIR__ . '/../deprecated/legacy-serve.php';
        _stattic_legacy_serve_control_request($versionDir, $serving, $requestHost, $requestPath, $requestUri, $requestMethod);
    }
    if (
        $requestPath === '/identity'
        || str_starts_with($requestPath, '/identity/')
        || str_starts_with($lowerRequestPath, '/__zero/auth/')
        || str_starts_with($lowerRequestPath, '/__spacefast/zero/auth/')
    ) {
        require_once __DIR__ . '/space-users.php';
        if (_stattic_space_users_prepare($privateRoot, $serving, $requestHost, $requestPath, $requestUri, $requestMethod, $overlay['usersProviderConfig'] ?? null)) {
            return;
        }
    }
    if (
        str_starts_with($lowerRequestPath, STATTIC_ZERO_CANONICAL_NAMESPACE_PATH . '/')
        || str_starts_with($lowerRequestPath, STATTIC_RUNTIME_NAMESPACE_PATH . '/zero/')
    ) {
        require_once __DIR__ . '/../deprecated/legacy-serve.php';
        _stattic_legacy_serve_control_request($versionDir, $serving, $requestHost, $requestPath, $requestUri, $requestMethod);
    }

    // The enforcement verdict, not the overlay flag: a Space that HAS grants but
    // admits this URL anonymously and unconditionally is still URL-stable and
    // keeps its shared-cache policy. Token presence, valid or not, pins the
    // response out of every shared cache: the edge keys on host+path+query,
    // ignores Vary, and looks up before PHP runs.
    $privateCache = _stattic_access_private_cache_flag()
        || $conditionalRewrite
        || _stattic_access_query_token_present()
        || in_array(rtrim($requestPath, '/'), ['/sell/return', '/sell/cancel'], true);
    if ($privateFileAlias && (!$privateCache || !in_array($requestMethod, ['GET', 'HEAD'], true))) {
        _stattic_private_file_alias_not_found();
    }

    if ($storageRequest && !$storageContentEntry) {
        _stattic_dispatch_storage(
            $privateRoot,
            $serving,
            $requestHost,
            $requestPath,
            $requestMethod
        );
    }

    // An entry-stage control path that dispatches HERE, after the access check,
    // because the bytes belong to the Space: a protected Space must challenge
    // for them like any other content.
    if (_stattic_control_path_entry_handler($originalRequestPath) === 'uploads_object') {
        require_once __DIR__ . '/storage.php';
        _stattic_uploads_serve($privateRoot, $spaceId, $originalRequestPath);
        exit;
    }
    // A page's connector data, after the same check its HTML passed.
    if (_stattic_control_path_entry_handler($originalRequestPath) === 'connectors') {
        require_once __DIR__ . '/connectors.php';
        _stattic_connectors_serve($privateRoot, $versionDir, $serving, $requestHost, $originalRequestPath, $requestMethod);
    }

    // The SDK, the collaboration manifest and its theme tokens all vary by
    // Space and version: content, not public infrastructure.
    if ($requestPath === STATTIC_SPACEFAST_SDK_PATH
        || $requestPath === STATTIC_SPACEFAST_CONSENT_PATH
        || $requestPath === STATTIC_SPACEFAST_COLLAB_MANIFEST_PATH
        || $requestPath === STATTIC_SPACEFAST_COLLAB_THEME_PATH) {
        require_once __DIR__ . '/../shared/bootstrap-config.php';
        require_once __DIR__ . '/spacefast-sdk.php';
        _stattic_serve_spacefast_sdk(
            $privateRoot,
            $serving,
            $requestHost,
            $requestMethod,
            $privateCache,
            $requestPath,
            $open
        );
    }
    // Whether a Space has analytics is the Space's own business, so t.js waits
    // for the access check too: a visitor who may not view a protected Space
    // gets the answer any other path there gives.
    if ($requestPath === STATTIC_SPACEFAST_TRACKER_PATH) {
        require_once __DIR__ . '/spacefast-sdk.php';
        _stattic_serve_spacefast_tracker($privateRoot, $serving, $privateCache);
    }
    // The Stats privacy page: after the access check too, so a private Space's
    // page is for the people who may open the Space.
    if ($requestPath === STATTIC_SPACEFAST_PRIVACY_PATH) {
        require_once __DIR__ . '/privacy.php';
        _stattic_serve_spacefast_privacy($serving, $requestHost, $open);
    }

    // Whether an anonymous visitor (a link unfurler) reads this exact URL,
    // independent of who is asking: every requester then gets the same page,
    // so the shared-cache copy agrees with what a scraper is served.
    // An editor session's page is never one; and on a protected Space that
    // lane never loaded the access engine to ask.
    $sharePreviewPublic = $open || (
        !$editorSession
        && _stattic_access_unfenced($serving, $requestHost, $requestPath)
        && _stattic_access_anonymous_admits($serving, $requestHost, $requestPath)
        && ($originalRequestPath === $requestPath
            || _stattic_access_anonymous_admits($serving, $requestHost, $originalRequestPath))
    );

    // ---- entry resolution ------------------------------------------------
    $sendContext = [
        'private_root' => $privateRoot,
        'space_id' => $spaceId,
        'version_id' => $versionId,
        'version_dir' => $versionDir,
        'root' => $root,
        'host' => $requestHost,
        'host_entry' => $hostEntry,
        'method' => $requestMethod,
        'serving' => $serving,
        'private_cache' => $privateCache,
        'request_varying' => $conditionalRewrite || $conditionalCandidate,
        'request_vary_headers' => $conditionalVary,
        'tag_preview' => $tagPreviewToken,
        'content_type_policy' => _stattic_serving_content_type_policy($serving),
        'open' => $open,
        'header_rules' => _stattic_v4_rule_section($rulesEntry, 'headers'),
        'edge_owns_placed_rules' => $edgeOwnsPlacedRules,
        'route_status' => $routeStatus,
        'private_file_alias' => $privateFileAlias,
        'icon_file_alias' => is_string($iconFileAliasSource),
        'share_preview_public' => $sharePreviewPublic,
        'request_uri' => $requestUri,
        // The URL the VISITOR asked for, never the rewritten one: the provider's
        // asset rewrite (C21/D146) keys on it, and a mount or a residue rewrite
        // moves the entry's key away from it.
        'client_path' => $originalRequestPath,
        'functions_assets_request' => $assetsRequest !== null,
    ];

    // The editor session was let past the visitor check for SpacePress Admin
    // and its files alone, so they answer it, never whatever else the version
    // published or routes at the same path. Every lane above answers only its
    // own reserved path, which the embedded lane never admits.
    if ($editorSession) {
        if (_stattic_v4_dispatch_spacepress($sendContext, $privateRoot, $requestMethod, $requestUri, $requestPath, $requestHost)) {
            return;
        }
        _stattic_send_platform_404(true, $requestPath, false);
    }

    // `?spacefast_view=1` selects the finalized preview document for this
    // committed path. The pointer is version-scoped in the Space overlay and
    // the artifact reader binds it back to that same version root.
    $previewArtifact = _stattic_v4_preview_artifact($serving, $requestPath, $requestMethod);
    if ($previewArtifact !== null) {
        _stattic_v4_serve_artifact_page(
            'preview',
            $previewArtifact,
            $requestPath,
            $serving,
            $privateCache
        );
    }

    // The platform's deny-all robots.txt outranks a published file at that path
    // only on a host kept out of indexes; an indexable host resolves /robots.txt
    // through the table and down the 404 ladder like any other path.
    if ($requestPath === '/robots.txt' && !empty($hostEntry['noindex'])) {
        $robots = _stattic_v4_entry($versionDir, $root, STATTIC_RUNTIME_RESPONSE_KEY_ROBOTS);
        if (is_array($robots)) {
            _stattic_v4_send_entry($sendContext, $robots, $requestPath);
        }
    }

    $page = $hasPages && !_stattic_path_is_reserved($requestPath)
        && !_stattic_lookup_not_found_is_terminal(ltrim($requestPath, '/'))
        ? _stattic_page_resolve($versionDir, $requestPath) : null;
    // Wrangler `assets.run_worker_first`: on these paths the worker answers
    // before any file does, so a committed file does not shadow it. The worker
    // can still read that file through its assets binding.
    $workerFirst = false;
    if ($assetsRequest === null && _stattic_version_has_functions($versionDir)) {
        require_once __DIR__ . '/functions-dispatch.php';
        $workerFirst = _stattic_functions_worker_first($versionDir, $requestPath);
    }
    // One page, one URL, as on Cloudflare Pages and Vercel: a visitor's GET or
    // HEAD for a page's own `.html` path moves to the URL that page is served
    // at. Only the URL the visitor asked for. A rewrite, mount or alias that
    // lands here, and a worker reading its own assets, still get the file.
    if (is_array($entry) && !$workerFirst && $assetsRequest === null && $page === null
        && is_string($entry[STATTIC_RUNTIME_RESPONSE_ENTRY_CANONICAL] ?? null)
        && $requestPath === $originalRequestPath
        && in_array($requestMethod, ['GET', 'HEAD'], true)) {
        _stattic_v4_send_entry($sendContext, [
            STATTIC_RUNTIME_RESPONSE_ENTRY_STATUS => 308,
            STATTIC_RUNTIME_RESPONSE_ENTRY_HEADERS => [
                'location' => $entry[STATTIC_RUNTIME_RESPONSE_ENTRY_CANONICAL],
            ],
            STATTIC_RUNTIME_RESPONSE_ENTRY_CACHE_CLASS => STATTIC_RUNTIME_CACHE_CLASS_REVALIDATE,
        ], $requestPath);
    }
    if (is_array($entry) && !$workerFirst) {
        // A draft/preview session must not be answered from an extracted file:
        // when the request carries one of the version's declared bypass cookies
        // AND the worker claims this path, the file yields to the pattern lane
        // below. The normal response at the same URL must also opt OUT of
        // wp.cloud's shared cache, which resolves host+path+query before PHP and
        // ignores Cookie/Vary: one cached published response would make this
        // request-time bypass unreachable.
        //
        // A content-addressed entry (compiled `imm` class) is carved out of both
        // sides: its bytes are identical in and out of a draft session, so it
        // keeps serving from disk and keeps its immutable year, which a
        // whole-site middleware claim would cost every hashed chunk.
        //
        // An assets-binding read is the worker asking for the file itself, so
        // nothing here may hand it back to the worker.
        $immutableEntry = ($entry[STATTIC_RUNTIME_RESPONSE_ENTRY_CACHE_CLASS] ?? null)
            === STATTIC_RUNTIME_CACHE_CLASS_IMMUTABLE;
        $bypassCookies = $immutableEntry || $assetsRequest !== null ? null : _stattic_v4_functions_static_bypass_cookies(
            $versionDir,
            $requestPath,
            $requestMethod,
        );
        // A non-empty list means the probe above already required
        // functions-dispatch.php.
        if ($bypassCookies === null || $bypassCookies === [] || !_stattic_functions_bypass_requested($bypassCookies)) {
            $entryContext = $sendContext;
            if ($bypassCookies !== null) {
                // The URL varies by a cookie the provider cannot put in its
                // cache key. Reuse the response boundary's existing no-store
                // disposition rather than relying on a response-time Vary.
                $entryContext['request_varying'] = true;
            }
            _stattic_v4_send_entry($entryContext, $entry, $requestPath);
        }
    }

    // Exact authored checkout routes already won above. Generic application
    // catch-alls and WordPress must not swallow the platform's defaults.
    require_once __DIR__ . '/sell.php';
    _stattic_sell_page_fallback($serving, $requestPath);

    // Cloudflare's `assets_navigation_prefers_asset_serving`: a browser
    // navigation that matched no file gets the SPA document without waking the
    // worker. The same URL fetched by script still reaches the worker, so both
    // answers vary by a request header the shared cache cannot key on: neither
    // may be stored, or whichever came first would answer the other.
    if (!$workerFirst && $assetsRequest === null && $page === null
        && in_array($requestMethod, ['GET', 'HEAD'], true)
        && !_stattic_lookup_not_found_is_terminal(ltrim($requestPath, '/'))
        && !_stattic_lookup_is_known_asset_extension(ltrim($requestPath, '/'))
        && _stattic_version_has_functions($versionDir)) {
        require_once __DIR__ . '/functions-dispatch.php';
        $spa = _stattic_functions_navigation_fallback($versionDir)
            ? _stattic_v4_entry($versionDir, $root, STATTIC_RUNTIME_RESPONSE_KEY_SPA)
            : null;
        if (is_array($spa)) {
            _stattic_cache_policy_request_varying(true);
            if (strtolower((string) ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '')) === 'navigate') {
                $spaContext = $sendContext;
                $spaContext['request_varying'] = true;
                _stattic_v4_send_entry($spaContext, $spa, $requestPath);
            }
        }
    }

    // SpacePress claimed paths (`/wp-json/spacepress/v1/*`, `/wp-json/spacepress-identity/v1/*`,
    // `/__spacefast/auth/*`, `/wp-admin/new/*`, `SP_ASSETS_URL`) + declared pages/routes.
    if ($isSpacepressVersion
        && _stattic_v4_dispatch_spacepress($sendContext, $privateRoot, $requestMethod, $requestUri, $requestPath, $requestHost)) {
        return;
    }

    // Cloudflare Functions worker routes (after static assets and SpacePress).
    _stattic_v4_dispatch_functions_routes($sendContext, $requestPath, $requestMethod);

    // Lazy fallback for deployed legacy Zero 0.8 and `content.managed` Spaces.
    // Normal static, CF-Worker, and SpacePress requests never require anything under `deprecated/`.
    // SpacePress previews (including branch previews where `immutable` is false) must never
    // fall through to legacy WordPress routes, which would boot against the production database.
    $needsLegacyFallback = !$isSpacepressPreview && (
        $page !== null
        || is_file($versionDir . '/zero/routes.php')
        || (empty($serving['immutable']) && !_stattic_path_is_reserved($requestPath) && (
            is_file($privateRoot . '/spaces/' . $spaceId . '/content-redirects.json')
            || is_file($privateRoot . '/spaces/' . $spaceId . '/wordpress-routes.json')
        ))
    );
    if ($needsLegacyFallback) {
        require_once __DIR__ . '/../deprecated/legacy-serve.php';
        if (_stattic_legacy_serve_fallback($sendContext, $requestPath, $requestMethod, $requestUri, $page, $hasPages)) {
            $GLOBALS['SPACEFAST_RUNTIME_DEFERRED_REQUEST'] = [
                'private_root' => $privateRoot,
                'method' => $requestMethod,
                'uri' => $requestUri,
                'path' => $requestPath,
                'host' => $requestHost,
            ];
            return;
        }
    }

    _stattic_render_method_declined_405_if_any();

    $lookup = ltrim($requestPath, '/');
    if ($page === null && !_stattic_lookup_not_found_is_terminal($lookup)
        && !_stattic_lookup_is_known_asset_extension($lookup)) {
        $spa = _stattic_v4_entry($versionDir, $root, STATTIC_RUNTIME_RESPONSE_KEY_SPA);
        if (is_array($spa)) {
            _stattic_v4_send_entry($sendContext, $spa, $requestPath);
        }
    }

    // A publisher error document, never the requested page, so no tag preview.
    $sendContext['tag_preview'] = null;
    $notFound = _stattic_v4_nearest_not_found($versionDir, $root, $requestPath);
    if (is_array($notFound)) {
        _stattic_v4_send_entry($sendContext, $notFound, $requestPath);
    }

    _stattic_send_platform_404($privateCache, $requestPath, $conditionalRewrite || $conditionalCandidate);
}

/** SpacePress's claimed paths for a SpacePress version; true when it answered. */
function _stattic_v4_dispatch_spacepress(
    array $sendContext,
    string $privateRoot,
    string $requestMethod,
    string $requestUri,
    string $requestPath,
    string $requestHost
): bool {
    require_once __DIR__ . '/../shared/spacepress.php';
    if (!_stattic_spacepress_try_serve($sendContext, $requestPath, $requestMethod)) {
        return false;
    }
    $GLOBALS['SPACEFAST_RUNTIME_DEFERRED_REQUEST'] = [
        'private_root' => $privateRoot, 'method' => $requestMethod, 'uri' => $requestUri,
        'path' => $requestPath, 'host' => $requestHost,
    ];
    return true;
}

// ---- version root + response tables ---------------------------------------

function _stattic_v4_version_root_artifact(string $versionDir, ?string $routeName = null): ?array
{
    // A finalized version is immutable. Cache only its tiny mutable pointer;
    // the content-addressed PHP artifact remains OPcache's responsibility.
    // The name only labels failure log lines, so it need not hash the path.
    $pointerRead = _sf_pointer_read('version-root:' . basename($versionDir), $versionDir . '/root.json');
    if ($pointerRead['kind'] === 'unavailable') {
        // Terminal here, not a null return: null means version-pending, whose
        // s-maxage=30 would park this failure in the shared edge cache.
        _stattic_render_runtime_unavailable_lazy('version_root_unreadable');
    }
    $pointer = $pointerRead['value'];
    if (!is_array($pointer) || !is_string($pointer['root'] ?? null)) {
        return null;
    }
    $root = _stattic_v4_include_artifact($versionDir . '/' . $pointer['root']);
    if ($root === false) {
        _stattic_render_runtime_unavailable_lazy('version_root_unreadable');
    }
    if (!is_array($root) || !is_array($root['tables'] ?? null)) {
        return null;
    }
    // The ROOT is the only thing the serve path validates; entries are validated
    // once, at finalize.
    _stattic_v4_assert_schema($root['schema'] ?? null, 'version root');
    $routeTables = is_array($root['route_tables'] ?? null) ? $root['route_tables'] : [];
    if ($routeName !== null && is_array($routeTables[$routeName] ?? null)) {
        $root['tables'] = $routeTables[$routeName];
    }
    return $root;
}

function _stattic_v4_preview_artifact(array $serving, string $requestPath, string $requestMethod): ?string
{
    if (!in_array($requestMethod, ['GET', 'HEAD'], true)
        || ($_GET[STATTIC_PAGE_PREVIEW_QUERY_NAME] ?? null) !== '1') {
        return null;
    }
    $pages = is_array($serving['pages'] ?? null) ? $serving['pages'] : [];
    $previews = is_array($pages['previews'] ?? null) ? $pages['previews'] : [];
    $artifact = $previews[$requestPath] ?? null;
    return is_string($artifact) && preg_match('/^[a-z0-9-]{1,240}$/', $artifact) === 1
        ? $artifact
        : null;
}

// The reserved pages the Space publishes but the table never routes: the
// finalized document answers the URL directly, with this response's own
// privacy deciding whether the edge may hold it.
function _stattic_v4_serve_artifact_page(
    string $pageId,
    string $artifact,
    string $requestPath,
    array $serving,
    bool $privateCache
): never {
    require_once __DIR__ . '/../shared/errors.php';
    _stattic_serve_page($pageId, [
        'status' => 200,
        'customizable' => true,
        'artifact' => $artifact,
        'request_path' => $requestPath,
        'serving' => $serving,
        'private' => $privateCache,
        'allow_host_in_help_url' => !$privateCache,
        'headers' => [
            'Cache-Control' => $privateCache
                ? STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE
                : STATTIC_DEFAULT_EDGE_CACHE_CONTROL,
        ],
    ]);
}

const STATTIC_UPLOADS_ASSETS_PREFIX = '/wp-content/uploads/a';
const STATTIC_UPLOADS_LIVE_PREFIX = '/wp-content/uploads/c';

function _stattic_v4_uploads_strip_prefix(string $requestPath, string $basePrefix): ?string
{
    $prefix = $basePrefix . '/';
    if (!str_starts_with($requestPath, $prefix)) {
        return null;
    }
    $relative = substr($requestPath, strlen($basePrefix));
    if (
        strlen($relative) <= 1
        || str_contains($relative, "\0")
        || str_contains($relative, '\\')
        || preg_match('~(?:^|/)\.\.(?:/|$)~', $relative) === 1
    ) {
        return null;
    }
    return $relative;
}

function _stattic_v4_uploads_asset_fallback_path(string $requestPath): ?string
{
    return _stattic_v4_uploads_strip_prefix($requestPath, STATTIC_UPLOADS_ASSETS_PREFIX);
}

function _stattic_v4_uploads_live_fallback_path(string $requestPath): ?string
{
    return _stattic_v4_uploads_strip_prefix($requestPath, STATTIC_UPLOADS_LIVE_PREFIX);
}

// A single table by default; sharded by sha256(key)[0:2] once the one file
// would exceed 512 KiB. The key hashed is the exact table key, `\0`-prefixed
// reserved keys included.
function _stattic_v4_entry(string $versionDir, array $root, string $key): ?array
{
    $tables = $root['tables'];
    $file = $tables['*'] ?? ($tables[substr(hash('sha256', $key), 0, 2)] ?? null);
    if (!is_string($file)) {
        return null;
    }
    $table = _stattic_v4_include_artifact($versionDir . '/' . $file);
    if ($table === false) {
        // Terminal: a null return means "no entry", which the ladder resolves to
        // a platform 404 with a long shared lifetime on a
        // live page off one failed include.
        _stattic_render_runtime_unavailable_lazy('response_table_unreadable');
    }
    if (!is_array($table)) {
        return null;
    }
    $entry = $table[$key] ?? null;
    return is_array($entry) ? $entry : null;
}

// The directory in a `\0404:<dir>` key is the published path with `404.html`
// stripped and every slash trimmed, `docs` or `docs/api`, so the probe carries
// NO leading slash, and the root's chain member is the bare `\0404` key.
function _stattic_v4_nearest_not_found(string $versionDir, array $root, string $requestPath): ?array
{
    $directory = trim(str_ends_with($requestPath, '/') ? $requestPath : dirname($requestPath), '/');
    while ($directory !== '') {
        $entry = _stattic_v4_entry($versionDir, $root, STATTIC_RUNTIME_RESPONSE_KEY_NOT_FOUND_PREFIX . $directory);
        if (is_array($entry)) {
            return $entry;
        }
        $slash = strrpos($directory, '/');
        $directory = $slash === false ? '' : substr($directory, 0, $slash);
    }
    return _stattic_v4_entry($versionDir, $root, STATTIC_RUNTIME_RESPONSE_KEY_NOT_FOUND);
}

// ---- sending an entry ------------------------------------------------------

// A static entry at a worker-claimed path can become a draft response when one
// of the version's declared bypass cookies is present. This answers the
// cacheability question WITHOUT a cookie on this request: the normal response
// must never warm a shared edge cache that would hide a later cookie from PHP.
// Null means the response is invariant; a list means it may vary, and names the
// cookies that turn this request into a dispatch (none when the policy itself
// could not be read).
/** @return list<string>|null */
function _stattic_v4_functions_static_bypass_cookies(string $versionDir, string $requestPath, string $requestMethod): ?array
{
    if (!in_array($requestMethod, ['GET', 'HEAD'], true)) {
        return null;
    }
    $configRead = _stattic_functions_config_read($versionDir);
    if ($configRead['kind'] === 'absent') {
        // Verified absence is the only state that proves this version has no
        // Functions cookie-bypass policy.
        return null;
    }
    if ($configRead['kind'] !== 'present') {
        // Unavailable/malformed configuration is NOT proof of no bypass. Keep
        // the ordinary response out of shared cache so a later healthy request
        // can recover the exact route/cookie answer without a stale edge HIT.
        return [];
    }
    // `present` already proved `artifact` is an array with its required fields.
    $artifact = $configRead['value']['artifact'];
    if (!array_key_exists('bypassCookies', $artifact) || !is_array($artifact['bypassCookies'])) {
        // Stricter than the dispatch lane on purpose: a config that does not
        // state its bypass policy cannot prove the response is invariant.
        return [];
    }
    if ($artifact['bypassCookies'] === []) {
        return null;
    }
    $cookies = array_values(array_filter(
        $artifact['bypassCookies'],
        static fn (mixed $cookie): bool => is_string($cookie) && $cookie !== ''
    ));
    require_once __DIR__ . '/functions-dispatch.php';
    $routesRead = _stattic_try_load_functions_routes_artifact($versionDir);
    if ($routesRead['kind'] === 'unavailable') {
        // The path table decides whether this static URL can vary. Failure is
        // not proof of no bypass, but the committed asset still owns this lane:
        // serve it no-store rather than replacing it with an invariant response
        // from the later Functions route lane.
        return $cookies;
    }
    if ($routesRead['kind'] === 'absent') {
        return null;
    }
    $route = _stattic_resolve_functions_route_action(
        $versionDir,
        ltrim($requestPath, '/'),
        $requestMethod,
    );
    return is_array($route) && ($route['action'] ?? null) === 'dispatch_functions' ? $cookies : null;
}

// Exits on every path that produces a response. It RETURNS only when the entry
// was an action that declined to handle the request, so the caller's ladder
// continues to the 404 tail.
function _stattic_v4_send_entry(array $context, array $entry, string $requestPath): void
{
    $action = is_array($entry[STATTIC_RUNTIME_RESPONSE_ENTRY_ACTION] ?? null)
        ? $entry[STATTIC_RUNTIME_RESPONSE_ENTRY_ACTION]
        : null;
    if ($action !== null) {
        _stattic_v4_dispatch_action($context, $action, $entry, $requestPath);
        return;
    }

    $method = (string) $context['method'];
    $status = is_int($entry[STATTIC_RUNTIME_RESPONSE_ENTRY_STATUS] ?? null)
        ? $entry[STATTIC_RUNTIME_RESPONSE_ENTRY_STATUS]
        : 200;
    if ($status === 200 && (int) $context['route_status'] >= 400) {
        // A notFound rewrite must not launder its 404 into a 200.
        $status = (int) $context['route_status'];
    }
    $headers = _stattic_v4_entry_headers($context, $entry);

    // A compiled redirect: the ordered lane never runs for it, so its two
    // guarantees are reproduced here. Every visitor method is admitted, and the
    // request's query rides across unless the destination states one.
    $isRedirect = $status >= 300 && $status < 400 && isset($headers['location']);
    if ($isRedirect) {
        if (!in_array($method, STATTIC_VISITOR_METHODS, true)) {
            _stattic_render_method_not_allowed_lazy(STATTIC_VISITOR_METHODS);
        }
        $redirectDestination = $headers['location'];
        $headers['location'] = _stattic_append_current_query_to_url($redirectDestination);
    } elseif (!in_array($method, ['GET', 'HEAD'], true)) {
        // A static entry serves representations and owns no verbs beyond them,
        // so a non-GET/HEAD request is not its to TERMINATE: it records
        // {GET, HEAD} into the Allow union and declines back to the ladder,
        // where a method-aware Zero pattern or Functions route may still claim
        // the method. If nothing claims it, the ladder renders the accumulated
        // 405, never the 404 tail, because this path exists. OPTIONS is not
        // special-cased anywhere here, so unclaimed it ends at the same
        // 405-with-Allow it always received, with no synthesized 204/Allow
        // probe answer.
        _stattic_method_decline(['GET', 'HEAD']);
        return;
    }

    if (
        $status === 200
        && in_array($method, ['GET', 'HEAD'], true)
        && str_starts_with(strtolower((string) ($headers['content-type'] ?? '')), 'text/html')
        && is_file((string) $context['version_dir'] . '/zero/config.json')
    ) {
        require_once __DIR__ . '/../deprecated/legacy-serve.php';
        _stattic_legacy_serve_prime_zero_document_session($context, $headers, $status, $method);
    }
    if (!empty($context['share_preview_public'])
        && $status === 200
        && str_starts_with(strtolower($headers['content-type'] ?? ''), 'text/html')) {
        // Tells public-page probes that anonymous visitors read this exact URL
        // with no constraining grant.
        header('X-Spacefast-Share-Image: eligible', true);
    }

    $noStore = _stattic_cache_policy_no_store_flags();
    $privateCache = (bool) $context['private_cache'] || _stattic_cache_policy_private_flags();
    $requestVarying = (bool) $context['request_varying'];
    $tagPreviewToken = $context['tag_preview'];

    // Redirects carry no representation body or Content-Type. The allowlist
    // governs published bytes, so applying it here would block compiled
    // canonical redirects (for example `/docs` -> `/docs/`) as opaque files.
    if (!$isRedirect) {
        $policy = _stattic_v4_content_type_policy_check($context, $headers);
        if ($policy !== null) {
            _stattic_render_content_type_blocked($policy);
        }
    }

    // Only cache-control is composed here, from the entry's class and whether the
    // response ended up shared-cacheable. An entry with no cache class shipped an
    // explicit policy, honored as-is unless this response is private, where a
    // public policy would be a disclosure.
    $cacheClass = is_string($entry[STATTIC_RUNTIME_RESPONSE_ENTRY_CACHE_CLASS] ?? null)
        ? $entry[STATTIC_RUNTIME_RESPONSE_ENTRY_CACHE_CLASS]
        : null;
    if ($cacheClass !== null) {
        $headers['cache-control'] = _sf_cache_control($cacheClass, !$privateCache);
    } elseif ($privateCache) {
        $headers['cache-control'] = STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE;
    }
    // Synthetic and request-varying responses occupy URLs no purge can
    // enumerate, so shared caches must age them out fast or not store them.
    if ($requestVarying) {
        $headers['cache-control'] = STATTIC_CACHE_CONTROL_NO_STORE;
    } elseif ($status >= 400 && !$privateCache) {
        $headers['cache-control'] = STATTIC_DEFAULT_EDGE_CACHE_CONTROL;
    }
    if ($noStore) {
        $headers['cache-control'] = STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE;
    }
    if ($isRedirect && $headers['location'] !== $redirectDestination) {
        // Copied the visitor's query string: see _stattic_redirect_cache_control.
        $headers['cache-control'] = STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE;
    }
    $headers = _stattic_v4_platform_response_headers($context, $headers, $privateCache);

    // The same validator identifies full and partial PHP representations.
    //
    // `et` is compiled UNQUOTED for both validator kinds (sha256 on the PHP lane,
    // nginx's `<hexmtime>-<hexsize>` on the accel lane) and quoted exactly once,
    // here. Splitting that ownership is what produced `""<sha>""`.
    $etag = is_string($entry[STATTIC_RUNTIME_RESPONSE_ENTRY_ETAG] ?? null)
        ? $entry[STATTIC_RUNTIME_RESPONSE_ENTRY_ETAG]
        : '';
    if ($etag !== '' && $status === 200) {
        $headers['etag'] = '"' . $etag . '"';
    }

    $blobSha = is_string($entry[STATTIC_RUNTIME_RESPONSE_ENTRY_BLOB] ?? null)
        ? $entry[STATTIC_RUNTIME_RESPONSE_ENTRY_BLOB]
        : null;
    $rawLength = $entry[STATTIC_RUNTIME_RESPONSE_ENTRY_LENGTH] ?? null;
    // Fail closed rather than serve a cacheable 200 with an empty body: without
    // a usable length every downstream lane silently sends zero bytes.
    if ($blobSha !== null && (!is_int($rawLength) || $rawLength < 0)) {
        _stattic_render_runtime_invariant_error_lazy('response-entry-length-missing', 'Runtime response entry has no body length.');
    }
    $length = is_int($rawLength) ? $rawLength : 0;
    $lane = (int) ($entry[STATTIC_RUNTIME_RESPONSE_ENTRY_LANE] ?? STATTIC_RUNTIME_RESPONSE_LANE_PHP);
    // Documents need the isolation headers nginx drops on the accel lane, and
    // that covers retained artifacts too, without requiring a republish.
    if (_stattic_server_file_is_document((string) ($headers['content-type'] ?? ''))) {
        $lane = STATTIC_RUNTIME_RESPONSE_LANE_PHP;
    }
    // Only an access verdict can authorize the reserved alias. A token merely
    // appearing on an otherwise-public URL still makes that response private,
    // but it does not create an alias another request may reuse.
    $privateProviderAsset = _stattic_access_private_cache_flag()
        && !_stattic_access_query_token_present()
        && (
            !empty($entry[STATTIC_RUNTIME_RESPONSE_ENTRY_ALLOWLISTED_EXT])
            || _stattic_v4_client_url_is_provider_asset((string) ($context['client_path'] ?? ''))
        );
    $privateFileAlias = !empty($context['private_file_alias']);
    if ($privateFileAlias && (!$privateProviderAsset || $lane !== STATTIC_RUNTIME_RESPONSE_LANE_ACCEL)) {
        _stattic_private_file_alias_not_found();
    }

    // wp.cloud forces recognized-extension client URLs into a public asset
    // policy. A protected accel-capable entry first redirects to the reserved
    // extension-safe alias; the target rechecks access and then keeps X-Accel.
    // Entries whose compiled headers require PHP remain on PHP on both URLs.
    if ($privateFileAlias) {
        $headers['cache-control'] = STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE;
    } elseif ($privateProviderAsset && !empty($context['icon_file_alias'])) {
        // This client URL is already extension-safe. Keep the existing accel
        // lane and private policy without redirecting to a second alias.
        $headers['cache-control'] = STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE;
    } elseif ($privateProviderAsset && $lane === STATTIC_RUNTIME_RESPONSE_LANE_ACCEL) {
        _stattic_private_file_alias_redirect((string) ($context['client_path'] ?? ''));
    } elseif ($privateProviderAsset) {
        $lane = STATTIC_RUNTIME_RESPONSE_LANE_PHP;
    }
    $blobRelativePath = $blobSha === null ? null : _stattic_blob_relative_key((string) $context['space_id'], $blobSha);

    if ($blobRelativePath === null) {
        _stattic_send_response_headers($headers);
        http_response_code($status);
        exit;
    }
    $absolutePath = (string) $context['private_root'] . '/' . $blobRelativePath;

    $normalizedHead = null;
    $sourceHeadLength = 0;
    $filtered = null;

    // Normalize platform-owned metadata and insert any missing SDK within a
    // bounded head window, then stream the rest of the published blob.
    if (str_starts_with(strtolower($headers['content-type'] ?? ''), 'text/html')) {
        $serving = is_array($context['serving']) ? $context['serving'] : [];
        $sdkTag = _stattic_static_page_sdk_tag($serving, $tagPreviewToken, (string) $blobSha);
        $stream = _stattic_v4_open_blob($absolutePath);
        $filterGroups = _stattic_static_tag_filter_groups($serving);
        if ($filterGroups !== []) {
            $filtered = _stattic_static_without_tag_blocks($stream, $filterGroups);
            if (is_resource($filtered)) {
                $length = fstat($filtered)['size'];
                $etag = '"' . hash('sha256', $etag . "\0without-static-tags\0" . serialize($filterGroups)) . '"';
                if ($status === 200) {
                    $headers['etag'] = $etag;
                }
                $lane = STATTIC_RUNTIME_RESPONSE_LANE_PHP;
            }
        }
        $head = stream_get_contents($filtered ?? $stream, min($length, STATTIC_HTML_STATIC_HEAD_BYTES));
        if (!is_string($head)) {
            fclose($stream);
            _stattic_render_runtime_invariant_error_lazy('file-missing', 'Runtime response blob could not be read.');
        }
        fclose($stream);
        // Only a version finalized for serve-time additions (its root says
        // `sdk_loader_runtime`) marks the metadata it generated, so only such a
        // version takes the runtime normalizer; every other version is served
        // by main's, unchanged.
        if (($serving['inject']['sdk_loader_runtime'] ?? null) === true) {
            $meta = _stattic_injection_on($serving, 'meta') && ($serving['inject']['platform_meta'] ?? null) !== false;
            $normalized = _stattic_normalize_runtime_share_image(
                $head,
                $status === 200 && !empty($context['share_preview_public']) && $meta,
                (string) $context['host'],
                (string) $context['client_path'],
                (string) $context['version_id'],
                $meta,
                ($serving['inject']['platform'] ?? null) === false
            );
        } else {
            $normalized = _stattic_normalize_auto_share_image(
                $head,
                $status === 200
                    && !empty($context['share_preview_public'])
                    && _stattic_injection_on($serving, 'meta'),
                (string) $context['host'],
                (string) $context['client_path'],
                (string) $context['version_id']
            );
        }
        if ($sdkTag !== '') {
            $normalized = _stattic_splice_sdk_tag($normalized, $sdkTag);
        }
        if ($normalized !== $head) {
            $normalizedHead = $normalized;
            $sourceHeadLength = strlen($head);
            $length += strlen($normalized) - $sourceHeadLength;
            $lane = STATTIC_RUNTIME_RESPONSE_LANE_PHP;
            // The edited head is part of the validator, so a tag-preview page
            // (its token is on the tag) never revalidates against the live
            // page, and every replica derives the same value.
            if ($status === 200) {
                $headers['etag'] = '"' . hash('sha256', $etag . "\0" . $normalized) . '"';
            }
        }
        // A worker reading a page finalize decorated through its assets
        // binding: the dispatch filter must not add the snippets again.
        $assetsNonce = (string) ($GLOBALS['SPACEFAST_FUNCTIONS_ASSETS_REQUEST']['nonce'] ?? '');
        if ($assetsNonce !== '' && _stattic_html_insert_blob_decorated($serving, (string) $blobSha)) {
            $stamp = _stattic_html_insert_decorated_stamp(
                (string) $context['private_root'],
                $assetsNonce,
                (string) $context['space_id'],
                (string) $context['version_id'],
                (string) $blobSha
            );
            if ($stamp !== null) {
                $headers[STATTIC_HTML_INSERT_DECORATED_HEADER] = $stamp;
            }
        }
        // A tag-preview page belongs to a short-lived draft session: never
        // stored past the default edge lifetime, whatever the entry declared.
        if ($tagPreviewToken !== null && !str_contains($headers['cache-control'] ?? '', 'no-store')) {
            $headers['cache-control'] = STATTIC_DEFAULT_EDGE_CACHE_CONTROL;
        }
    }

    if ($lane === STATTIC_RUNTIME_RESPONSE_LANE_ACCEL && $status === 200) {
        _stattic_v4_ensure_blob($absolutePath);
        _stattic_send_server_file(
            $absolutePath,
            (string) $context['private_root'],
            $headers,
            $status
        );
    }

    $offset = 0;
    if ($status === 200) {
        $headers['accept-ranges'] = 'bytes';
        $validator = $headers['etag'] ?? '';
        _stattic_v4_enforce_preconditions($headers);
        // Range is defined for GET only. Unsupported/malformed range sets are
        // ignored; serving the whole representation is allowed for multipart.
        $ifRange = $_SERVER['HTTP_IF_RANGE'] ?? null;
        if ($method === 'GET' && ($ifRange === null || ($validator !== '' && $ifRange === $validator))) {
            $range = _stattic_v4_byte_range((string) ($_SERVER['HTTP_RANGE'] ?? ''), $length);
            if ($range === false) {
                $headers['content-range'] = 'bytes */' . $length;
                $headers['content-length'] = '0';
                $headers['cache-control'] = STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE;
                $headers['a8c-edge-cache'] = 'no-cache';
                _stattic_send_response_headers($headers);
                http_response_code(416);
                exit;
            }
            if (is_array($range)) {
                [$offset, $end] = $range;
                $headers['content-range'] = 'bytes ' . $offset . '-' . $end . '/' . $length;
                $length = $end - $offset + 1;
                $status = 206;
                // A provider cache that ignores Range must not store a slice
                // under the full representation's URL.
                $headers['cache-control'] = STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE;
                $headers['a8c-edge-cache'] = 'no-cache';
            }
        }
    }

    if ($method === 'HEAD') {
        $headers['content-length'] = (string) $length;
        _stattic_send_response_headers($headers);
        http_response_code($status);
        exit;
    }

    $stream = $filtered ?? _stattic_v4_open_blob($absolutePath);
    $streamOffset = $normalizedHead === null ? $offset : $sourceHeadLength + max(0, $offset - strlen($normalizedHead));
    if (($streamOffset > 0 || $filtered !== null) && fseek($stream, $streamOffset) !== 0) {
        fclose($stream);
        _stattic_render_runtime_invariant_error_lazy('response-range-seek-failed', 'Runtime could not seek the response body.');
    }
    $headers['content-length'] = (string) $length;
    _stattic_send_response_headers($headers);
    http_response_code($status);
    if ($normalizedHead !== null && $offset < strlen($normalizedHead)) {
        $prefix = substr($normalizedHead, $offset, $length);
        echo $prefix;
        $length -= strlen($prefix);
    }
    _stattic_stream_file($stream, $length);
    fclose($stream);
    exit;
}

// The platform's own header ownership over one table response: the
// private-content boundary, then the two headers a publisher may never decide.
function _stattic_v4_platform_response_headers(array $context, array $headers, bool $privateCache): array
{
    _stattic_platform_vary_headers(
        is_array($context['request_vary_headers'] ?? null)
            ? $context['request_vary_headers']
            : []
    );
    if ($privateCache) {
        _stattic_platform_vary_headers(['Cookie']);
        $headers = array_change_key_case(
            _stattic_private_content_response_headers($headers),
            CASE_LOWER
        );
        _stattic_clear_private_content_response_headers();
    }
    if (function_exists('_stattic_frame_response_headers')) {
        $headers = _stattic_frame_response_headers(
            is_array($context['serving'] ?? null) ? $context['serving'] : [],
            (string) ($context['client_path'] ?? '/'),
            $headers
        );
    }
    // An author's policy written before Stats set its origins at publish
    // still lets the consent script and the tracker connect.
    foreach (array_keys($headers) as $name) {
        if (strtolower((string) $name) === 'content-security-policy') {
            require_once __DIR__ . '/tracker.php';
            $headers = _stattic_spacefast_stats_csp_headers(
                is_array($context['serving'] ?? null) ? $context['serving'] : [],
                (string) ($context['host'] ?? ''),
                $headers
            );
            break;
        }
    }
    $headers['x-content-type-options'] = 'nosniff';
    if (!empty($context['host_entry']['noindex'])) {
        $headers['x-robots-tag'] = 'noindex, nofollow';
    }
    return $headers;
}

// C21/D146: whether the provider's asset rewrite would claim this CLIENT URL.
// The allowlist is the generated one the compiler flags `xa` from, so both sides
// read one authority.
function _stattic_v4_client_url_is_provider_asset(string $clientPath): bool
{
    $slash = strrpos($clientPath, '/');
    $name = $slash === false ? $clientPath : substr($clientPath, $slash + 1);
    $dot = strrpos($name, '.');
    if ($dot === false) {
        return false;
    }
    return in_array(strtolower(substr($name, $dot + 1)), STATTIC_RUNTIME_PROVIDER_ASSET_EXTENSIONS, true);
}

function _stattic_v4_content_type_policy_check(array $context, array $headers): ?array
{
    $policy = $context['content_type_policy'];
    if (!is_array($policy)) {
        return null;
    }
    $contentType = $headers['content-type'] ?? '';
    return _stattic_content_type_allowlist_permits($policy, $contentType) ? null : $policy;
}

// A return here means the bytes are local; a missing blob is an invariant
// violation, never a page.
function _stattic_v4_ensure_blob(string $absolutePath): void
{
    if (!is_file($absolutePath)) {
        _stattic_render_runtime_invariant_error_lazy('file-missing', 'Runtime response entry points to a missing blob.');
    }
}

/** @return resource */
function _stattic_v4_open_blob(string $absolutePath)
{
    $stream = fopen($absolutePath, 'rb');
    if ($stream === false) {
        _stattic_render_runtime_invariant_error_lazy('file-missing', 'Runtime response entry points to a missing blob.');
    }
    return $stream;
}

// ---- action entries --------------------------------------------------------

function _stattic_v4_dispatch_action(array $context, array $action, array $entry, string $requestPath): void
{
    $type = is_string($action['t'] ?? null) ? $action['t'] : '';
    $serving = is_array($context['serving']) ? $context['serving'] : [];
    // The action's methods are enforced HERE, before any dispatch, or not at
    // all: every lane below hands the request to a module that has no idea which
    // methods this table key declared. A `404` action declares nothing servable,
    // so it is not method-gated.
    if ($type !== STATTIC_RUNTIME_RESPONSE_ACTION_NOT_FOUND) {
        $methods = is_array($action['methods'] ?? null) ? $action['methods'] : null;
        // A listing is a compiled page carrying no `methods` of its own.
        if ($methods === null && $type === STATTIC_RUNTIME_RESPONSE_ACTION_LISTING) {
            $methods = ['GET', 'HEAD'];
        }
        if ($methods !== null && !in_array((string) $context['method'], $methods, true)) {
            $allow = array_values(array_filter($methods, 'is_string'));
            _stattic_render_method_not_allowed_lazy($allow === [] ? ['GET', 'HEAD'] : $allow);
        }
    }
    if ($type === STATTIC_RUNTIME_RESPONSE_ACTION_ZERO) {
        if (in_array($serving['zero_generation'] ?? null, ['v2', 'spacepress', 'sp_v1', 'tp_v1'], true)) {
            _stattic_problem_response(410, 'zero_legacy_retired', 'This Zero 0.8 version is retired. Open the Space live hostname.', ['details' => ['live_hostname' => $serving['live_hostname'] ?? null]]);
        }
        require_once __DIR__ . '/../deprecated/legacy-serve.php';
        _stattic_legacy_serve_zero_action($context, $action, $requestPath);
    }
    if ($type === 'php') {
        if (in_array((string) $context['method'], ['TRACE', 'CONNECT'], true)) {
            _stattic_render_method_not_allowed_lazy();
        }
        _stattic_problem_response(
            410,
            'php_functions_retired',
            'PHP Functions have been retired.',
            [],
            ['Cache-Control' => STATTIC_CACHE_CONTROL_NO_STORE]
        );
    }
    if ($type === STATTIC_RUNTIME_RESPONSE_ACTION_LISTING) {
        _stattic_v4_serve_listing($context, $action, $entry, $requestPath);
    }
    if ($type === STATTIC_RUNTIME_RESPONSE_ACTION_NOT_FOUND) {
        return;
    }
    _stattic_render_runtime_invariant_error_lazy('route-action-metadata-missing', 'Runtime response action metadata is unknown.');
}

// A protected listing is joined per request from row fragments, so a visitor
// only ever sees the rows they may see.
function _stattic_v4_serve_listing(array $context, array $action, array $entry, string $requestPath): never
{
    $shell = is_string($action['shell'] ?? null)
        ? _stattic_v4_blob_contents($context, $action['shell'])
        : null;
    if ($shell === null) {
        _stattic_render_runtime_invariant_error_lazy('file-missing', 'Runtime listing shell is missing.');
    }
    $open = (bool) $context['open'];
    $rows = '';
    foreach (is_array($action['rows'] ?? null) ? $action['rows'] : [] as $row) {
        if (!is_array($row) || !is_string($row[0] ?? null) || !is_string($row[1] ?? null)) {
            continue;
        }
        // Rows are keyed by their committed path so this check can be made.
        if (!$open && _stattic_v4_listing_row_visible($context, $row[0]) !== true) {
            continue;
        }
        $fragment = _stattic_v4_blob_contents($context, $row[1]);
        if (is_string($fragment)) {
            $rows .= $fragment;
        }
    }

    // The entry's compiled header set, with this version's `_headers` rules
    // applied over it exactly as a compiled body gets them, ships with the
    // joined body through the same platform boundary the entry lane applies.
    $headers = _stattic_v4_platform_response_headers(
        $context,
        _stattic_v4_entry_headers($context, $entry),
        (bool) $context['private_cache']
    );
    $policy = _stattic_cache_policy([
        'private' => (bool) $context['private_cache'],
        'public' => STATTIC_DEFAULT_EDGE_CACHE_CONTROL,
    ]);
    $headers = array_merge(
        $headers,
        array_change_key_case(_stattic_cache_policy_header_map($policy), CASE_LOWER)
    );
    $headers['content-type'] = 'text/html; charset=utf-8';
    $body = str_replace(STATTIC_RUNTIME_LISTING_ROWS_MARKER, $rows, $shell);
    $headers['content-length'] = (string) strlen($body);
    _stattic_send_response_headers($headers);
    http_response_code(200);
    if ((string) $context['method'] !== 'HEAD') {
        echo $body;
    }
    exit;
}

// Probe-only: a row the visitor cannot reach is omitted, never challenged for.
function _stattic_v4_listing_row_visible(array $context, string $path): bool
{
    require_once __DIR__ . '/access-rules.php';
    $admitted = _stattic_enforce_scoped_admission(
        is_array($context['serving']) ? $context['serving'] : [],
        (string) $context['host'],
        '/' . ltrim($path, '/'),
        true,
        false
    );
    return $admitted !== null;
}

function _stattic_v4_blob_contents(array $context, string $sha): ?string
{
    $relative = _stattic_blob_relative_key((string) $context['space_id'], $sha);
    if ($relative === null) {
        return null;
    }
    $body = file_get_contents((string) $context['private_root'] . '/' . $relative);
    return is_string($body) ? $body : null;
}

// The "\0rules" entry carries both sections under the entry's ACTION key, the
// same slot every other non-file entry uses, with `redirects`/`headers`
// sections: the only shape the compiler emits.
// The hostnames this version's edge-placed rules were scoped to at finalize,
// carried once beside the rule sections. Empty whenever nothing was placed.
function _stattic_v4_rule_placed_hostnames(?array $rulesEntry): array
{
    $hostnames = $rulesEntry[STATTIC_RUNTIME_RESPONSE_ENTRY_ACTION][STATTIC_RUNTIME_RESPONSE_ENTRY_PLACED_HOSTNAMES] ?? null;
    return is_array($hostnames) ? array_values($hostnames) : [];
}

function _stattic_v4_rule_section(?array $rulesEntry, string $section): ?array
{
    $rules = $rulesEntry[STATTIC_RUNTIME_RESPONSE_ENTRY_ACTION][$section] ?? null;
    if (!is_array($rules) || (empty($rules['exact']) && empty($rules['pattern']))) {
        return null;
    }
    return [
        'exact' => $rules['exact'] ?? [],
        'pattern' => $rules['pattern'] ?? [],
    ];
}

// The complete header set for one table response: the entry's compiled `h` with
// the version's `_headers` rules applied over it. The rules match against the
// CLIENT path, because a mount prefix or a residue rewrite moves the table key
// that answers away from the URL the visitor asked for.
function _stattic_v4_entry_headers(array $context, array $entry): array
{
    $headers = [];
    foreach (is_array($entry[STATTIC_RUNTIME_RESPONSE_ENTRY_HEADERS] ?? null) ? $entry[STATTIC_RUNTIME_RESPONSE_ENTRY_HEADERS] : [] as $name => $value) {
        // Retained artifacts keep serving; discard browser state controls that
        // an older compiler admitted before applying the current rule policy.
        if (is_string($name) && is_scalar($value) && !isset(SPACEFAST_SPACE_CONTROLLED_HEADERS[strtolower(trim($name))])) {
            $headers[strtolower($name)] = (string) $value;
        }
    }
    $forcedDownloadContentType = strtolower((string) ($headers['content-disposition'] ?? '')) === 'attachment'
        ? ($headers['content-type'] ?? null)
        : null;
    [$ruleHeaders, $removed] = _stattic_v4_rule_headers($context);
    // Removals run first and survive collection, so a rule can delete a header
    // the compiler put in `h` and not only one an earlier rule set.
    foreach (array_keys($removed) as $name) {
        unset($headers[(string) $name]);
    }
    foreach ($ruleHeaders as $name => $value) {
        $headers[$name] = $value;
    }
    // PHP-like tenant bytes are always inert downloads. Publisher rules may
    // customize ordinary response metadata, but cannot turn executable-looking
    // uploads back into browser-rendered content or remove the attachment gate.
    if (is_string($forcedDownloadContentType) && $forcedDownloadContentType !== '') {
        $headers['content-type'] = $forcedDownloadContentType;
        $headers['content-disposition'] = 'attachment';
    }
    return $headers;
}

/**
 * The version's `_headers` rules, evaluated once per request against the
 * client path and the request host.
 *
 * @return array{0: array<string, string>, 1: array<string, mixed>} [set, removed]
 */
function _stattic_v4_rule_headers(array $context): array
{
    static $memo = null;
    if (is_array($memo)) {
        return $memo;
    }
    $rules = $context['header_rules'] ?? null;
    if (!is_array($rules)) {
        return $memo = [[], []];
    }
    require_once __DIR__ . '/headers.php';
    $clientPath = is_string($context['client_path'] ?? null) && $context['client_path'] !== ''
        ? (string) $context['client_path']
        : '/';
    [$headers, $removed] = _stattic_collect_response_headers(
        $rules,
        (string) $context['host'],
        $clientPath,
        !empty($context['edge_owns_placed_rules'])
    );
    $lowered = [];
    foreach ($headers as $name => $value) {
        if (is_string($name) && is_string($value)) {
            $lowered[strtolower($name)] = $value;
        }
    }
    return $memo = [$lowered, $removed];
}

// Cloudflare Functions dynamic route dispatch (runs after static assets and SpacePress).
function _stattic_v4_dispatch_functions_routes(array $context, string $requestPath, string $requestMethod): void
{
    $versionDir = (string) $context['version_dir'];
    $lookup = ltrim($requestPath, '/');

    // An assets-binding read never re-enters the worker that made it: a miss
    // takes the version's not-found handling (SPA document, 404 page, 404).
    if (empty($context['functions_assets_request']) && _stattic_version_has_functions($versionDir)) {
        require_once __DIR__ . '/functions-dispatch.php';
        $functionsRoute = _stattic_resolve_functions_route_action($versionDir, $lookup, $requestMethod);
        // A path the table claims at other methods ends at a 405, never a fall
        // through to the SPA index or a 404: the route exists, the verb does
        // not. The router's Allow joins the union, which the caller renders once
        // every lane has had its chance.
        if (is_array($functionsRoute) && !empty($functionsRoute['method_not_allowed'])) {
            $allow = array_values(array_filter($functionsRoute['allow'] ?? [], 'is_string'));
            _stattic_method_decline($allow === [] ? ['GET', 'HEAD'] : $allow);
        }
        if (is_array($functionsRoute) && ($functionsRoute['action'] ?? null) === 'dispatch_functions') {
            // A dispatch holds this PHP-FPM worker while its relay, purge, and
            // log callbacks re-enter the same pool, so cap concurrent dispatches
            // below the box's FPM pool size.
            require_once __DIR__ . '/../shared/admission.php';
            _stattic_admission_acquire_functions_dispatch((string) $context['private_root'], is_array($context['serving']) ? $context['serving'] : []);
            _stattic_functions_dispatch(
                $versionDir,
                (string) $context['space_id'],
                (string) $context['version_id'],
                $requestPath,
                $requestMethod,
                (string) $context['host'],
                (bool) $context['private_cache'],
                is_array($context['serving']) ? $context['serving'] : []
            );
        }
    }
}

// The one 403 terminal: `$code` stays a caller's word, because the page id
// would rewrite it and change the JSON representation.
function _stattic_v4_render_forbidden(string $pageId, string $code, string $message): never
{
    require_once __DIR__ . '/../shared/errors.php';
    $context = [
        'status' => 403,
        'headers' => ['Cache-Control' => STATTIC_CACHE_CONTROL_NO_STORE],
        'message' => $message,
        'code' => $code,
    ];
    // The denied page leads with "Access denied" and carries its copy in the
    // denial slot, so a fence reads exactly like the lane-less deny in
    // access-rules.php: same words, nothing about the Space disclosed.
    if ($pageId === 'denied') {
        $context['fragment'] = '<p class="sf-copy">' . _stattic_html_escape($message) . '</p>';
    }
    _stattic_serve_page($pageId, $context);
    exit;
}

// Navigation lanes a whole-host redirect answers first (see the call above).
const STATTIC_REDIRECT_FIRST_HANDLERS = ['access_account_start', 'access_unlock', 'access_door', 'access_link_trampoline'];

// The entry-stage rows of the control-path table, walked in table order. Only
// paths the front door admitted reach here.
function _stattic_dispatch_control_path(array $serving, string $requestPath, string $requestHost, string $privateRoot): void
{
    $handler = _stattic_control_path_entry_handler($requestPath);
    // uploads_object and connectors dispatch further down, after the access
    // check: their bytes are Space content.
    if ($handler === null || $handler === 'uploads_object' || $handler === 'connectors') {
        return;
    }
    require_once __DIR__ . '/access-rules.php';
    if ($handler === 'comments_exchange' || $handler === 'stats_exchange' || $handler === 'notices_exchange') {
        require_once __DIR__ . '/spacefast-sdk.php';
    }
    if ($handler === 'sell_exchange' || $handler === 'sell_client' || $handler === 'sell_status') {
        require_once __DIR__ . '/sell.php';
    }
    if ($handler === 'space_client') {
        require_once __DIR__ . '/connectors.php';
    }
    match ($handler) {
        'share_oauth_callback' => _stattic_share_oauth_callback($serving, $requestHost),
        'access_client_script' => _stattic_access_handle_client_script(),
        'access_account_start' => _stattic_access_handle_account_start($serving, $requestHost),
        'access_session' => _stattic_access_handle_session($serving, $requestHost),
        'access_session_verify' => _stattic_access_handle_session_verify($serving, $requestHost),
        'access_logout' => _stattic_access_handle_logout($requestHost),
        'access_password' => _stattic_access_handle_password($serving, $requestHost, $privateRoot),
        'access_unlock' => _stattic_access_handle_unlock($serving, $requestHost, $privateRoot),
        'access_link_trampoline' => _stattic_access_handle_link_trampoline($serving, $requestHost, $privateRoot),
        'access_email' => _stattic_access_handle_email_verification($serving, $requestHost, $privateRoot),
        'access_request' => _stattic_access_handle_request_invite($serving, $requestHost, $privateRoot),
        'comments_exchange' => _stattic_comments_handle_exchange($privateRoot, $serving, $requestHost, $requestPath),
        'stats_exchange' => _stattic_stats_session_handle_exchange($privateRoot, $serving, $requestHost),
        'notices_exchange' => _stattic_notices_ticket_handle_exchange($privateRoot, $serving, $requestHost),
        'sell_exchange' => _stattic_sell_handle_exchange($privateRoot, $serving, $requestHost, $requestPath),
        'sell_client' => _stattic_sell_handle_client(),
        'space_client' => _stattic_space_client_serve($requestPath),
        'sell_status' => _stattic_sell_handle_status($serving),
        'access_link_entry' => _stattic_access_handle_link_entry($serving, $requestPath, $requestHost),
        'access_in' => _stattic_access_handle_in($serving, $requestPath, $requestHost),
        'access_legacy_redeem' => _stattic_access_handle_legacy_redeem($serving, $requestHost),
        'access_door' => _stattic_access_handle_door($serving, $requestHost),
    };
}

// An unknown page_id is a validation error, never a silent degrade.
function _stattic_runtime_tombstone_page_variant(string $pageId): ?array
{
    $variant = STATTIC_TOMBSTONE_VARIANTS[$pageId] ?? null;
    return $variant === null ? null : [
        'page_id' => $variant['template_id'],
        'status' => $variant['status'],
        'body' => $variant['body'],
        'robots' => $variant['robots'],
        'cache_control' => $variant['cache_control'],
    ];
}

function _stattic_render_platform_action(array $action, bool $privateCache = false, bool $allowHostInHelpUrl = false): never
{
    $actionKind = $action['action'] ?? null;
    if ($actionKind === 'tombstone') {
        // Reason-differentiated tombstones (STATTIC_TOMBSTONE_VARIANTS): CSAM
        // takes the undeployed page so it carries no signal the host existed.
        $pageId = $action['page_id'] ?? null;
        $variant = is_string($pageId) ? _stattic_runtime_tombstone_page_variant($pageId) : null;
        // Fail closed: a tombstone that cannot name its variant must never fall
        // back through to the Space's own bytes.
        if ($variant === null) {
            _stattic_render_runtime_invariant_error_lazy('route-action-metadata-missing', 'Runtime tombstone page id is missing.');
        }
        // The variant's policy is the floor: the CSAM variant is no-store, and
        // an unvalidated action must not talk the edge into holding it.
        $policy = _stattic_cache_policy([
            'private' => $privateCache,
            'public' => (string) ($action['cache_control'] ?? $variant['cache_control']),
        ]);
        $headers = ['Cache-Control' => $policy['cache_control']];
        if ($variant['robots']) {
            $headers['X-Robots-Tag'] = 'noindex, nofollow';
        }
        _stattic_render_platform_page_lazy(
            $variant['page_id'],
            $variant['status'],
            $headers,
            $variant['body'],
            $policy['private'],
            $allowHostInHelpUrl && !$policy['private']
        );
    }
    if ($actionKind === 'platform_error') {
        $policy = _stattic_cache_policy([
            'private' => $privateCache,
            'public' => (string) ($action['cache_control'] ?? STATTIC_CACHE_CONTROL_NO_STORE),
        ]);
        $headers = ['Cache-Control' => $policy['cache_control']];
        if (is_array($action['response_headers'] ?? null)) {
            foreach ($action['response_headers'] as $name => $value) {
                if (is_string($name) && is_string($value) && $name !== '' && $value !== '') {
                    $headers[$name] = $value;
                }
            }
        }
        _stattic_render_platform_page_lazy(
            (string) ($action['page_id'] ?? 'runtime-invariant-error'),
            (int) ($action['status'] ?? 503),
            $headers,
            (string) ($action['message'] ?? "Runtime platform error.\n"),
            $policy['private'],
            $allowHostInHelpUrl && !$policy['private']
        );
    }
    if ($actionKind === 'robots_txt') {
        http_response_code(200);
        header('Content-Type: ' . (string) ($action['content_type'] ?? 'text/plain; charset=utf-8'), false);
        _stattic_send_cache_policy_headers(
            $privateCache,
            (string) ($action['cache_control'] ?? 'public, max-age=0, s-maxage=300, must-revalidate')
        );
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo STATTIC_NOINDEX_ROBOTS_BODY;
        }
        exit;
    }

    _stattic_render_runtime_invariant_error_lazy('route-action-metadata-missing', 'Runtime platform action metadata is malformed.');
}

function _stattic_undeployed_action(): array
{
    return _stattic_platform_error_action('undeployed', STATTIC_UNDEPLOYED_STATUS, STATTIC_UNDEPLOYED_BODY, STATTIC_CACHE_CONTROL_NO_STORE);
}

function _stattic_method_not_allowed_action(array $allowedMethods = ['GET', 'HEAD']): array
{
    return _stattic_platform_error_action('method-not-allowed', 405, "Method Not Allowed\n", 'no-store', ['Allow' => implode(', ', $allowedMethods)]);
}

function _stattic_matched_host_route_action(array $route): array
{
    $action = $route['route_action'] ?? null;
    if (
        is_array($action)
        && in_array(($action['action'] ?? null), ['serve', 'redirect', 'proxy', 'robots_txt', 'platform_error', 'tombstone'], true)
    ) {
        return $action;
    }
    _stattic_render_runtime_invariant_error_lazy('route-action-metadata-missing', 'Runtime host route action metadata is missing.');
}

function _stattic_v4_match_host_route(array $routes, string $requestPath, string $requestMethod): ?array
{
    foreach ($routes as $route) {
        if (!is_array($route)) {
            continue;
        }
        $method = is_string($route['method'] ?? null) ? strtoupper($route['method']) : null;
        if ($method !== null && $method !== $requestMethod) {
            continue;
        }
        $remainder = _stattic_v4_match_path_prefix((string) ($route['location'] ?? '/'), $requestPath);
        if ($remainder === null) {
            continue;
        }
        $route['_remainder'] = $remainder;
        return $route;
    }
    return null;
}

/**
 * Where a matched `serve` mount sends a request: the version it pins (else
 * `$versionId`, the host's own) and the path inside that version. Null when
 * the mount's target prefix is no valid path.
 *
 * @return array{version_id: ?string, path: string}|null
 */
function _stattic_v4_mount_target(array $matchedRoute, array $action, ?string $versionId): ?array
{
    $targetPrefix = _stattic_canonical_request_path((string) ($action['target_prefix'] ?? '/'));
    if ($targetPrefix === null) {
        return null;
    }
    $pinned = $action['version_id'] ?? null;
    return [
        'version_id' => is_string($pinned) && $pinned !== '' ? $pinned : $versionId,
        'path' => _stattic_join_request_path($targetPrefix, (string) ($matchedRoute['_remainder'] ?? '/')),
    ];
}

function _stattic_v4_match_path_prefix(string $prefix, string $requestPath): ?string
{
    $normalized = rtrim($prefix, '/');
    if ($normalized === '' || $normalized === '/') {
        return $requestPath;
    }
    if ($requestPath === $normalized) {
        return '/';
    }
    if (str_starts_with($requestPath, $normalized . '/')) {
        return substr($requestPath, strlen($normalized));
    }
    return null;
}

// The enforcement verdict, not the overlay flag, as on the content path. `open`
// is false for every Space that has Grants, including a Public one, and a
// private redirect carries the private-content headers: a public custom
// domain's www -> apex redirect would tell crawlers `noindex`.
function _stattic_v4_route_redirect_private(bool $open, array $serving, string $requestHost, string $requestPath): bool
{
    if ($open) {
        return false;
    }
    if (_stattic_access_query_token_present()) {
        return true;
    }
    require_once __DIR__ . '/access-rules.php';
    return !_stattic_access_anonymous_admits($serving, $requestHost, $requestPath);
}

function _stattic_send_route_redirect(array $action, string $remainder, bool $privateCache = false): never
{
    $destination = _stattic_append_path_to_url((string) $action['destination'], $remainder);
    $location = _stattic_append_current_query_to_url($destination);
    _stattic_send_cache_policy_headers(
        $privateCache,
        _stattic_redirect_cache_control($location, $destination, STATTIC_DEFAULT_EDGE_CACHE_CONTROL)
    );
    header('Location: ' . $location, true, (int) ($action['status'] ?? 302));
    exit;
}

function _stattic_send_platform_404(bool $privateCache, string $requestPath, bool $requestVarying): never
{
    // Structural backstop: the SPA fallback and publisher-404 entries above are
    // static entries that decline non-GET/HEAD into the union, so the union must
    // win again here. A skipped-for-method path never reports 404, whichever
    // rung the ladder ran out on.
    _stattic_render_method_declined_405_if_any();
    require_once __DIR__ . '/../shared/errors.php';
    $serving = is_array($GLOBALS['SPACEFAST_PAGE_SERVING'] ?? null) ? $GLOBALS['SPACEFAST_PAGE_SERVING'] : [];
    // Intermediaries can disagree about decoding a residual dot segment further,
    // so its miss must never become a shared 404.
    $policy = _stattic_cache_policy([
        'private' => $privateCache || $requestVarying,
        'no_store' => $requestVarying,
        'public' => _stattic_path_has_residual_dot_segment($requestPath)
            ? STATTIC_CACHE_CONTROL_NO_STORE
            : STATTIC_DEFAULT_EDGE_CACHE_CONTROL,
    ]);
    _stattic_serve_page('404', [
        'status' => 404,
        'headers' => ['Cache-Control' => $policy['cache_control']],
        'private' => $policy['private'],
        'allow_host_in_help_url' => !$policy['private'],
        'message' => 'Not Found',
        'code' => 'not_found',
        'customizable' => $serving !== [],
        'serving' => $serving,
        'request_path' => _stattic_runtime_request_path(),
    ]);
    exit;
}

function _stattic_action_allows_method(?array $action, string $requestMethod): bool
{
    if (!is_array($action) || !array_key_exists('methods', $action)) {
        return true;
    }
    return is_array($action['methods']) && in_array($requestMethod, $action['methods'], true);
}

// Reserved and asset-looking paths never fall through to the SPA fallback.
//
// `/` is deliberately NOT reserved: it is the first application route a shell
// owns. This branch is only reached when nothing answered `/` already, so a
// version with a real index is unaffected. A version whose homepage IS the
// configured 200 fallback (no inferable root index) would otherwise 404 at its
// own front door.
function _stattic_lookup_not_found_is_terminal(string $lookup): bool
{
    $path = trim(strtolower($lookup), '/');
    if (
        $path === '.well-known/spacefast-runtime'
        || $path === '.well-known/stattic-runtime'
    ) {
        return true;
    }
    if (in_array($path, STATTIC_RUNTIME_PRIVATE_COMPILE_FILES, true) || in_array($path, STATTIC_RUNTIME_PRIVATE_CONFIG_FILES, true)) {
        return true;
    }
    return _stattic_path_has_hidden_segment($path);
}

// A denylist, not "any extension present", so dotted client-side routes stay
// SPA-eligible; finalize's readiness probe decides by the same generated list.
function _stattic_lookup_is_known_asset_extension(string $path): bool
{
    return in_array(strtolower((string) pathinfo($path, PATHINFO_EXTENSION)), STATTIC_RUNTIME_LOOKUP_ASSET_EXTENSIONS, true);
}

function _stattic_render_platform_page_lazy(string $pageId, int $status, array $headers = [], string $fallback = '', ?bool $private = null, bool $allowHostInHelpUrl = false): void
{
    require_once __DIR__ . '/../shared/errors.php';
    _stattic_render_platform_page($pageId, $status, $headers, $fallback, $private, $allowHostInHelpUrl);
}

function _stattic_render_method_not_allowed_lazy(array $allowedMethods = ['GET', 'HEAD']): void
{
    _stattic_render_platform_action(_stattic_method_not_allowed_action($allowedMethods));
}

// A lane's contribution to the request's Allow union: "this path is mine at
// THESE methods, but not at the one asked". Recording instead of terminating is
// what lets a later lane (a Functions route behind a static file) claim the
// method the earlier one refused.
function _stattic_method_decline(array $allowedMethods): void
{
    $union = is_array($GLOBALS['SPACEFAST_METHOD_DECLINED_ALLOW'] ?? null)
        ? $GLOBALS['SPACEFAST_METHOD_DECLINED_ALLOW']
        : [];
    foreach ($allowedMethods as $method) {
        if (is_string($method) && $method !== '') {
            $union[$method] = true;
        }
    }
    $GLOBALS['SPACEFAST_METHOD_DECLINED_ALLOW'] = $union;
}

// The accumulated 405, rendered only when some lane declined for its method.
// Ordered by the visitor-method table so the emitted Allow is stable no matter
// which lane recorded first.
function _stattic_render_method_declined_405_if_any(): void
{
    $union = $GLOBALS['SPACEFAST_METHOD_DECLINED_ALLOW'] ?? null;
    if (!is_array($union) || $union === []) {
        return;
    }
    $allow = array_values(array_intersect(STATTIC_VISITOR_METHODS, array_keys($union)));
    foreach (array_keys($union) as $method) {
        if (!in_array($method, $allow, true)) {
            $allow[] = (string) $method;
        }
    }
    _stattic_render_method_not_allowed_lazy($allow === [] ? ['GET', 'HEAD'] : $allow);
}

// How each collaboration document is loaded, as the `sec-fetch-dest` the
// browser sets: the `<script>` tags fetch sdk.js and the t.js it writes as
// `script`, the manifest arrives through the SDK's `fetch()` as `empty`, and
// the theme arrives both ways — as the `<link>` sdk.js writes for a self-built
// UI (`style`), and as the default UI's own `fetch()` of the same bytes to
// adopt them inside its shadow root (`empty`). A dest outside this list is not
// the page's subresource and gets no Referer scope.
function _stattic_spacefast_sdk_access_dests(string $requestPath): array
{
    return match ($requestPath) {
        STATTIC_SPACEFAST_SDK_PATH, STATTIC_SPACEFAST_CONSENT_PATH, STATTIC_SPACEFAST_TRACKER_PATH => ['script'],
        STATTIC_SPACEFAST_COLLAB_THEME_PATH => ['style', 'empty'],
        STATTIC_SPACEFAST_COLLAB_MANIFEST_PATH => ['empty'],
        default => [],
    };
}

// Select the same-origin referring page's canonical path when a protected Space
// fetches one of its SDK/collab/tracker subresources. Authorization still runs
// through `_stattic_access_enforce_v4` (both authenticated sessions and
// path-scoped public Grants); never authorize on Referer alone.
function _stattic_spacefast_sdk_access_path(string $requestHost, string $requestPath): string
{
    $dest = strtolower(trim((string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')));
    if (!in_array($dest, _stattic_spacefast_sdk_access_dests($requestPath), true)) {
        return $requestPath;
    }
    $fetchSite = strtolower(trim((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
    if ($fetchSite !== '' && $fetchSite !== 'same-origin') {
        return $requestPath;
    }
    $normalizedHost = _stattic_normalize_hostname($requestHost);
    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '') {
        $originScheme = parse_url($origin, PHP_URL_SCHEME);
        $originHost = parse_url($origin, PHP_URL_HOST);
        if (
            !is_string($originScheme)
            || !in_array(strtolower($originScheme), ['http', 'https'], true)
            || !is_string($originHost)
            || $originHost === ''
            || _stattic_normalize_hostname($originHost) !== $normalizedHost
        ) {
            return $requestPath;
        }
    }
    $referer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
    $refererScheme = $referer === '' ? null : parse_url($referer, PHP_URL_SCHEME);
    $refererHost = $referer === '' ? null : parse_url($referer, PHP_URL_HOST);
    $refererPath = $referer === '' ? null : parse_url($referer, PHP_URL_PATH);
    if (
        !is_string($refererScheme)
        || !in_array(strtolower($refererScheme), ['http', 'https'], true)
        || !is_string($refererHost)
        || !is_string($refererPath)
        || $refererPath === ''
        || _stattic_normalize_hostname($refererHost) !== $normalizedHost
    ) {
        return $requestPath;
    }
    $canonicalRefererPath = _stattic_canonical_request_path($refererPath);
    if ($canonicalRefererPath === null) {
        return $requestPath;
    }
    return $canonicalRefererPath;
}

// Space-scoped and unversioned: every app tier reaches this same handler, and a
// publish or rollback only changes the code calling it, never its records.
function _stattic_dispatch_storage(
    string $privateRoot,
    array $serving,
    string $requestHost,
    string $requestPath,
    string $requestMethod
): void {
    require_once __DIR__ . '/storage.php';
    _stattic_storage_handle(
        $privateRoot,
        $serving,
        $requestHost,
        $requestPath,
        $requestMethod
    );
}

// Fallback for callers outside the main serve pipeline; a verified-token allow
// populates the §3.2 identity-forwarding seam consumed by runtime/proxy.php.
function _stattic_enforce_access_for_proxy(array $serving, string $requestHost, string $requestPath, string $requestUri): void
{
    if (!empty($GLOBALS['SPACEFAST_ACCESS_ENFORCED'])) {
        return;
    }
    require_once __DIR__ . '/access-rules.php';
    $GLOBALS['SPACEFAST_ACCESS_ENFORCED'] = true;
    if (_stattic_enforce_scoped_admission($serving, $requestHost, $requestPath, false, false)) {
        _stattic_access_private_cache_flag(true);
    }
}

// Matching runs against the compiled Content-Type. Metadata is the single
// serve-time truth (nosniff), so bytes can never smuggle past the allowlist.
function _stattic_serving_content_type_policy(array $serving): ?array
{
    $policy = $serving['content_types'] ?? null;
    return is_array($policy) && is_array($policy['allowed'] ?? null) ? $policy : null;
}

function _stattic_content_type_allowlist_permits(array $policy, string $contentType): bool
{
    $normalized = strtolower(trim(explode(';', $contentType, 2)[0]));
    return array_any($policy['allowed'], static function (mixed $pattern) use ($normalized): bool {
        if (!is_string($pattern) || $pattern === '') {
            return false;
        }
        $pattern = strtolower($pattern);
        return str_ends_with($pattern, '/*')
            ? str_starts_with($normalized, substr($pattern, 0, -1))
            : $normalized === $pattern;
    });
}

function _stattic_render_content_type_blocked(array $policy): never
{
    $message = is_string($policy['blocked_message'] ?? null) && $policy['blocked_message'] !== ''
        ? $policy['blocked_message']
        : 'This file type is not served on this space.';
    // no-store: the policy clears on the next overlay swap, so it must never
    // outlive it in a shared cache.
    _stattic_response_send(403, $message . "\n", 'text/plain; charset=utf-8', [
        'Cache-Control' => 'no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
    ]);
}

// Call for an existing successful GET/HEAD representation, after transformations
// have cleared any validator that describes the original blob instead.
function _stattic_v4_enforce_preconditions(array $headers): void
{
    $validator = $headers['etag'] ?? '';
    $ifMatch = $_SERVER['HTTP_IF_MATCH'] ?? null;
    $ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
    if (is_string($ifMatch) && !_stattic_v4_etag_matches($ifMatch, $validator, false)) {
        $headers['cache-control'] = STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE;
        $headers['a8c-edge-cache'] = 'no-cache';
        $headers['content-length'] = '0';
        _stattic_send_response_headers($headers);
        http_response_code(412);
        exit;
    }
    if (is_string($ifNoneMatch) && _stattic_v4_etag_matches($ifNoneMatch, $validator, true)) {
        $headers['cache-control'] = STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE;
        $headers['a8c-edge-cache'] = 'no-cache';
        unset($headers['content-length']);
        _stattic_send_response_headers($headers);
        http_response_code(304);
        exit;
    }
}

function _stattic_v4_etag_matches(string $condition, string $etag, bool $weak): bool
{
    if (trim($condition) === '*') {
        return true;
    }
    if ($etag === '') {
        return false;
    }
    if (!preg_match('/^\s*(?:W\/)?"[^"\r\n]*"(?:\s*,\s*(?:W\/)?"[^"\r\n]*")*\s*$/D', $condition)) {
        return false;
    }
    preg_match_all('/(?:W\/)?"[^"\r\n]*"/', $condition, $tags);
    foreach ($tags[0] as $tag) {
        if (($weak ? preg_replace('/^W\//', '', $tag) : $tag) === $etag) {
            return true;
        }
    }
    return false;
}
