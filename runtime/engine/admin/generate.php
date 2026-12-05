<?php
declare(strict_types=1);

require_once __DIR__ . '/legacy-zero.php';

require_once __DIR__ . '/../shared/context.php';
require_once __DIR__ . '/../shared/egress.php';
require_once __DIR__ . '/../shared/finalizer-protocol.generated.php';
require_once __DIR__ . '/../shared/safety.php';
require_once __DIR__ . '/../shared/artifacts.php';
require_once __DIR__ . '/../shared/pointers.php';
require_once __DIR__ . '/../shared/native-process.php';
// A published capsule's schema is created here, over the same MySQL broker the
// serving lanes use, never a subprocess.
require_once __DIR__ . '/../shared/db-broker.php';
require_once __DIR__ . '/../shared/space-identity.php';

function _stattic_runtime_routes_from_hostname_intent(string $routeName, array $intent): array
{
    $productionHostnames = _stattic_runtime_hostname_list($intent['production_hostnames'] ?? []);
    $noindexProductionHostnames = array_fill_keys(_stattic_runtime_hostname_list($intent['noindex_production_hostnames'] ?? []), true);
    $versionHostnames = _stattic_runtime_version_hostname_entries($intent['version_hostnames'] ?? []);
    $served = array_fill_keys($productionHostnames, true) + array_fill_keys(array_keys($versionHostnames), true);
    // Spec "Routing And Headers": version URLs and non-production hosts are ALWAYS
    // noindex; _headers can never override X-Robots-Tag on noindex-classed hosts.
    $routes = [];
    foreach ($productionHostnames as $hostname) {
        $routes[] = [
            'hostname' => $hostname,
            'path_prefix' => '/',
            'mount' => 'strip_prefix',
            'target' => ['type' => 'route', 'route_name' => $routeName],
            'options' => ['noindex' => $routeName !== 'production' || isset($noindexProductionHostnames[$hostname])],
        ];
    }
    // The intent is the complete retained-version map, not just the version being
    // activated, so activating a new version never orphans older ver- URLs.
    foreach ($versionHostnames as $hostname => $targetVersionId) {
        $routes[] = [
            'hostname' => $hostname,
            'path_prefix' => '/',
            'mount' => 'strip_prefix',
            'target' => ['type' => 'version', 'version_id' => $targetVersionId],
            'options' => ['noindex' => true],
        ];
    }
    foreach (_stattic_runtime_host_canonical_redirects($intent['host_canonical_redirects'] ?? [], $served) as $route) {
        $routes[] = $route;
    }
    foreach (_stattic_runtime_proxy_host_routes($intent['proxy_host_routes'] ?? []) as $route) {
        $routes[] = $route;
    }
    return $routes;
}

function _stattic_runtime_proxy_host_routes(mixed $raw): array
{
    if (!is_array($raw)) {
        _stattic_problem_response(422, 'invalid_proxy_host_routes', 'Proxy host routes must be an array.');
    }
    $routes = [];
    $seen = [];
    foreach ($raw as $entry) {
        if (!is_array($entry) || !is_string($entry['hostname'] ?? null) || !is_string($entry['upstream'] ?? null)) {
            _stattic_problem_response(422, 'invalid_proxy_host_route', 'Proxy host route entries must carry hostname and upstream.');
        }
        $hostname = _stattic_runtime_normalize_route_hostname($entry['hostname']);
        $pathPrefix = _stattic_runtime_route_path_prefix($entry);
        $upstream = (string) $entry['upstream'];
        $key = $hostname . "\n" . $pathPrefix;
        if ($hostname === '' || isset($seen[$key]) || !_stattic_runtime_proxy_upstream_public($upstream)) {
            _stattic_problem_response(422, 'invalid_proxy_host_route', 'Proxy host route is invalid.');
        }
        $seen[$key] = true;
        $routes[] = [
            'hostname' => $hostname,
            'path_prefix' => $pathPrefix,
            'mount' => 'strip_prefix',
            'target' => ['type' => 'host_proxy', 'upstream' => $upstream],
            'options' => ['noindex' => !empty($entry['noindex'])],
        ];
    }
    return $routes;
}

function _stattic_runtime_host_canonical_redirects(mixed $raw, array $served): array
{
    if (!is_array($raw)) {
        _stattic_problem_response(422, 'invalid_host_canonical_redirects', 'Host canonical redirects must be an array.');
    }
    $routes = [];
    $seen = [];
    foreach ($raw as $redirect) {
        if (!is_array($redirect) || !is_string($redirect['from'] ?? null) || !is_string($redirect['to'] ?? null)) {
            _stattic_problem_response(422, 'invalid_host_canonical_redirect', 'Host canonical redirect is invalid.');
        }
        $from = _stattic_runtime_normalize_route_hostname($redirect['from']);
        $to = trim($redirect['to']);
        $status = (int) ($redirect['status'] ?? 308);
        if (
            $from === ''
            || $to === ''
            || !in_array($status, [301, 302, 307, 308], true)
            || !_stattic_runtime_redirect_target_safe($to, 'redirect')
        ) {
            _stattic_problem_response(422, 'invalid_host_canonical_redirect', 'Host canonical redirect is invalid.');
        }
        // A host that is served directly must never be canonicalized away.
        if (isset($served[$from]) || isset($seen[$from])) {
            continue;
        }
        $seen[$from] = true;
        $routes[] = [
            'hostname' => $from,
            'path_prefix' => '/',
            'mount' => 'strip_prefix',
            'target' => ['type' => 'host_redirect', 'destination' => $to, 'status' => $status],
            'options' => ['noindex' => false],
        ];
    }
    return $routes;
}

function _stattic_runtime_version_hostname_entries(mixed $raw): array
{
    if (!is_array($raw)) {
        _stattic_problem_response(422, 'invalid_version_hostnames', 'Version hostnames must be an array.');
    }
    $entries = [];
    foreach ($raw as $entry) {
        if (!is_array($entry) || !is_string($entry['hostname'] ?? null) || !is_string($entry['version_id'] ?? null)) {
            _stattic_problem_response(422, 'invalid_version_hostname', 'Version hostname entries must carry hostname and version_id.');
        }
        $normalized = _stattic_runtime_normalize_route_hostname($entry['hostname']);
        $targetVersionId = _stattic_runtime_id($entry['version_id'], 'version_id');
        if ($normalized === '') {
            _stattic_problem_response(422, 'invalid_version_hostname', 'Version hostname is invalid.');
        }
        $entries[$normalized] = $targetVersionId;
    }
    return $entries;
}

function _stattic_runtime_hostname_list(mixed $raw): array
{
    if (!is_array($raw)) {
        _stattic_problem_response(422, 'invalid_hostnames', 'Hostnames must be an array.');
    }
    $hostnames = [];
    foreach ($raw as $hostname) {
        if (!is_string($hostname)) {
            _stattic_problem_response(422, 'invalid_hostname', 'Hostname is invalid.');
        }
        $normalized = _stattic_runtime_normalize_route_hostname($hostname);
        if ($normalized === '') {
            _stattic_problem_response(422, 'invalid_hostname', 'Hostname is invalid.');
        }
        $hostnames[$normalized] = true;
    }
    return array_keys($hostnames);
}

// Every caller already holds a strict preflight snapshot of the stored intent.
// Reusing it here keeps every potentially failing read before the route/access
// mutation.
function _stattic_runtime_store_hostname_intent_from_snapshot(
    string $privateRoot,
    string $spaceId,
    array $routes,
    mixed $previousIntent,
    array $claims = [],
): void {
    if ($previousIntent !== null && (!is_array($previousIntent) || !is_array($previousIntent['routes'] ?? null))) {
        throw new RuntimeException('runtime hostname intent is invalid');
    }
    $previousRoutes = is_array($previousIntent) && is_array($previousIntent['routes'] ?? null)
        ? $previousIntent['routes']
        : [];
    $changedHostnames = _stattic_runtime_hostname_intent_repoint_diff($previousRoutes, $routes);
    _stattic_runtime_write_json_atomic(_stattic_space_root($privateRoot, $spaceId) . '/hostname-intent.json', [
        'space_id' => $spaceId,
        'routes' => $routes,
        'updated_at' => gmdate('c'),
    ]);
    // A diagnostic in every caller shape: with claims it names the operation
    // that caused it, without them a bare record. Never a delivery.
    _stattic_runtime_journal_management_diagnostic($privateRoot, $claims, [
        'event' => 'space_hostname_intent_updated',
        'space_id' => $spaceId,
        'route_count' => count($routes),
        'hostnames' => $changedHostnames,
    ]);
}

function _stattic_runtime_hostname_intent_repoint_diff(array $previousRoutes, array $routes): array
{
    $previousTargets = _stattic_runtime_hostname_intent_targets($previousRoutes);
    $targets = _stattic_runtime_hostname_intent_targets($routes);
    $changed = [];
    foreach ($previousTargets as $hostname => $target) {
        if (!array_key_exists($hostname, $targets) || $targets[$hostname] !== $target) {
            $changed[] = $hostname;
        }
    }
    return $changed;
}

// The hostnames an intent change owes a purge: added, removed, or re-pointed,
// noindex included because it rides cached headers. A host whose routes are
// unchanged serves the same bytes, so a new version host or a moved branch
// alias purges only itself, never every retained version host.
function _stattic_runtime_hostname_intent_purge_diff(array $previousRoutes, array $routes): array
{
    $previousTargets = _stattic_runtime_hostname_intent_targets($previousRoutes, true);
    $targets = _stattic_runtime_hostname_intent_targets($routes, true);
    $changed = [];
    foreach (array_keys($previousTargets + $targets) as $hostname) {
        if (($previousTargets[$hostname] ?? null) !== ($targets[$hostname] ?? null)) {
            $changed[] = (string) $hostname;
        }
    }
    return $changed;
}

// Every call site passes already-normalized routes; re-running normalization
// here would let a read of stored state 422.
function _stattic_runtime_hostname_intent_targets(array $routes, bool $withNoindex = false): array
{
    $targets = [];
    foreach ($routes as $route) {
        if (!is_array($route) || !is_string($route['hostname'] ?? null)) {
            continue;
        }
        $targets[$route['hostname']][] = [
            'path_prefix' => is_string($route['path_prefix'] ?? null) ? $route['path_prefix'] : '/',
            'mount' => is_string($route['mount'] ?? null) ? $route['mount'] : 'strip_prefix',
            'target' => is_array($route['target'] ?? null) ? $route['target'] : [],
            ...($withNoindex ? ['noindex' => !empty($route['options']['noindex'])] : []),
        ];
    }
    foreach ($targets as &$entries) {
        // asort is stable, so equal encodings (identical entries) keep their order.
        $order = array_map(static fn (array $entry): string => (string) json_encode($entry), $entries);
        asort($order, SORT_STRING);
        $entries = array_values(array_replace($order, $entries));
    }
    unset($entries);
    return $targets;
}

// Rides the journal event so the control plane can scope provider purges
// (spec "Cache Management").
function _stattic_runtime_affected_intent_hostnames(string $privateRoot, string $spaceId, ?string $routeName, ?string $versionId = null): array
{
    $intent = _stattic_runtime_space_routing_doc(_stattic_space_root($privateRoot, $spaceId), 'intent');
    return $intent === null ? [] : _stattic_runtime_affected_intent_hostnames_from_routes($intent['routes'], $routeName, $versionId);
}

function _stattic_runtime_affected_intent_hostnames_from_routes(array $routes, ?string $routeName, ?string $versionId = null): array
{
    $hostnames = [];
    foreach ($routes as $route) {
        if (!is_array($route) || !is_string($route['hostname'] ?? null)) {
            continue;
        }
        $target = is_array($route['target'] ?? null) ? $route['target'] : [];
        $matchesRoute = $routeName !== null
            && ($target['type'] ?? null) === 'route'
            && ($target['route_name'] ?? null) === $routeName;
        $matchesVersion = $versionId !== null
            && ($target['type'] ?? null) === 'version'
            && ($target['version_id'] ?? null) === $versionId;
        $matchesHostRoute = $routeName !== null
            && in_array(($target['type'] ?? null), ['host_proxy', 'host_redirect'], true);
        if ($matchesRoute || $matchesVersion || $matchesHostRoute) {
            $hostnames[$route['hostname']] = true;
        }
    }
    return array_keys($hostnames);
}

// Mirrors RUNTIME_CHANGED_PATHS_MAX in the shared contract (parity-guarded in
// apps/control-plane/src/runtime/php-policy-parity.test.ts).
const STATTIC_RUNTIME_CHANGED_PATHS_MAX = 900;

// An invalid or over-cap set degrades to []: a host-wide purge, never a
// rejected mutation.
function _stattic_runtime_changed_path_list(mixed $raw, ?bool &$known = null): array
{
    $known = false;
    if (!is_array($raw) || count($raw) > STATTIC_RUNTIME_CHANGED_PATHS_MAX) {
        return [];
    }
    $paths = [];
    foreach ($raw as $path) {
        if (!is_string($path) || $path === '' || $path[0] !== '/' || strlen($path) > 2048) {
            return [];
        }
        $paths[$path] = true;
    }
    $known = true;
    return array_keys($paths);
}

function _stattic_runtime_store_space_tombstones(string $privateRoot, string $spaceId, array $hostnames, string $mode = 'replace', ?string $reason = null, ?string $category = null): int
{
    $spaceId = _stattic_runtime_id($spaceId, 'space_id');
    $tombstonePath = _stattic_space_root($privateRoot, $spaceId) . '/tombstones.json';
    $tombstones = [];
    $existing = _stattic_runtime_read_json_strict($tombstonePath);
    $metadata = [];
    $existingHostnames = [];
    if (is_array($existing) && is_array($existing['hostnames'] ?? null)) {
        foreach ($existing['hostnames'] as $hostname) {
            if (!is_string($hostname)) {
                continue;
            }
            $existingHostnames[$hostname] = true;
            if ($mode !== 'replace') {
                $normalized = _stattic_runtime_normalize_route_hostname($hostname);
                if ($normalized !== '') {
                    $tombstones[$normalized] = true;
                    $metadata[$normalized] = $existing['hostname_metadata'][$normalized] ?? [
                        'reason' => $existing['reason'] ?? null,
                        'category' => $existing['category'] ?? null,
                    ];
                }
            }
        }
    }
    foreach ($hostnames as $hostname) {
        if (!is_string($hostname)) {
            continue;
        }
        $normalized = _stattic_runtime_normalize_route_hostname($hostname);
        if ($normalized === '') {
            _stattic_problem_response(422, 'invalid_hostname', 'Hostname is invalid.');
        }
        if ($mode === 'remove') {
            unset($tombstones[$normalized], $metadata[$normalized]);
        } else {
            $tombstones[$normalized] = true;
            $prior = $metadata[$normalized] ?? $existing['hostname_metadata'][$normalized] ?? [];
            if ($prior === [] && isset($existingHostnames[$normalized])) {
                $prior = ['reason' => $existing['reason'] ?? null, 'category' => $existing['category'] ?? null];
            }
            $metadata[$normalized] = [
                'reason' => $reason ?? $prior['reason'] ?? null,
                'category' => $category ?? $prior['category'] ?? null,
            ];
        }
    }
    // Absence preserves existing metadata so a follow-up host edit never silently
    // downgrades a CSAM/DMCA tombstone to the generic page.
    if ($reason === null && is_array($existing) && is_string($existing['reason'] ?? null)) {
        $reason = $existing['reason'];
    }
    if ($category === null && is_array($existing) && is_string($existing['category'] ?? null)) {
        $category = $existing['category'];
    }
    $record = [
        'space_id' => $spaceId,
        'hostnames' => array_keys($tombstones),
        'hostname_metadata' => $metadata,
        'updated_at' => gmdate('c'),
    ];
    if ($reason !== null && $reason !== '') {
        $record['reason'] = $reason;
    }
    if ($category !== null && $category !== '') {
        $record['category'] = $category;
    }
    _stattic_runtime_write_json_atomic($tombstonePath, $record);
    return count($tombstones);
}

function _stattic_runtime_normalize_route(array $route): array
{
    $hostname = isset($route['hostname']) && is_string($route['hostname'])
        ? _stattic_runtime_normalize_route_hostname($route['hostname'])
        : '';
    if ($hostname === '') {
        _stattic_problem_response(422, 'invalid_hostname', 'Route hostname is invalid.');
    }
    $pathPrefix = _stattic_runtime_route_path_prefix($route);
    $mount = isset($route['mount']) && is_string($route['mount']) && in_array($route['mount'], ['strip_prefix', 'preserve_path'], true)
        ? $route['mount']
        : 'strip_prefix';
    $target = is_array($route['target'] ?? null) ? $route['target'] : null;
    if (!is_array($target) || !is_string($target['type'] ?? null)) {
        _stattic_problem_response(422, 'invalid_route_target', 'Route target is invalid.');
    }
    if ($target['type'] === 'version') {
        if (!is_string($target['version_id'] ?? null)) {
            _stattic_problem_response(422, 'invalid_route_target', 'Version route target requires version_id.');
        }
        $normalizedTarget = [
            'type' => 'version',
            'version_id' => _stattic_runtime_id($target['version_id'], 'version_id'),
        ];
    } elseif ($target['type'] === 'route') {
        if (!is_string($target['route_name'] ?? null)) {
            _stattic_problem_response(422, 'invalid_route_target', 'Route pointer target requires route_name.');
        }
        $normalizedTarget = [
            'type' => 'route',
            'route_name' => _stattic_runtime_id($target['route_name'], 'route_name'),
        ];
    } elseif ($target['type'] === 'host_redirect') {
        $destination = is_string($target['destination'] ?? null) ? $target['destination'] : '';
        $status = (int) ($target['status'] ?? 308);
        if (
            $destination === ''
            || !in_array($status, [301, 302, 307, 308], true)
            || !_stattic_runtime_redirect_target_safe($destination, 'redirect')
        ) {
            _stattic_problem_response(422, 'invalid_route_target', 'Host redirect route target is invalid.');
        }
        $normalizedTarget = [
            'type' => 'host_redirect',
            'destination' => $destination,
            'status' => $status,
        ];
    } elseif ($target['type'] === 'host_proxy') {
        $upstream = is_string($target['upstream'] ?? null) ? $target['upstream'] : '';
        if ($upstream === '' || !_stattic_runtime_proxy_upstream_public($upstream)) {
            _stattic_problem_response(422, 'invalid_route_target', 'Host proxy route target is invalid.');
        }
        $normalizedTarget = [
            'type' => 'host_proxy',
            'upstream' => $upstream,
        ];
    } else {
        _stattic_problem_response(422, 'invalid_route_target', 'Route target type is invalid.');
    }
    $options = is_array($route['options'] ?? null) ? $route['options'] : [];
    return [
        'hostname' => $hostname,
        'path_prefix' => $pathPrefix,
        'mount' => $mount,
        'target' => $normalizedTarget,
        'options' => [
            'noindex' => !empty($options['noindex']),
        ],
    ];
}

function _stattic_runtime_normalize_route_hostname(string $hostname): string
{
    $hostname = _stattic_normalize_hostname($hostname);
    return preg_match('/^(\\*\\.)?[a-z0-9.-]{1,253}$/', $hostname) === 1 ? $hostname : '';
}

function _stattic_runtime_normalize_route_path(string $path): string
{
    $path = trim($path);
    if ($path === '' || $path === '/') {
        return '/';
    }
    $normalized = _stattic_canonical_request_path('/' . trim($path, '/'));
    if ($normalized === null) {
        _stattic_problem_response(422, 'invalid_route_path', 'Route path is invalid.');
    }
    return $normalized;
}

function _stattic_runtime_route_path_prefix(array $route): string
{
    return isset($route['path_prefix']) && is_string($route['path_prefix'])
        ? _stattic_runtime_normalize_route_path($route['path_prefix'])
        : '/';
}

// A box serves one Space, so every route-index write recomputes the whole index
// from the Space directories on disk; nothing is patched per hostname. A
// deleted Space's directory keeps its tombstones, so the directories are still
// enumerated, and a write for one of them recomputes state another may be
// mutating. Overlay sync, composition and the pointer swap therefore serialize
// on routes/index.lock (innermost lock; site -> space -> index ordering, see
// admin/management.php).
function _stattic_runtime_rebuild_route_index(string $privateRoot): void
{
    _stattic_runtime_with_route_index_lock($privateRoot, static function () use ($privateRoot): void {
        foreach (_stattic_runtime_space_roots_strict($privateRoot) as $spaceRoot) {
            _stattic_runtime_repair_space_overlay($privateRoot, basename((string) $spaceRoot));
        }
        _stattic_runtime_publish_route_index($privateRoot);
    });
}

function _stattic_runtime_update_route_index(string $privateRoot, string $spaceId, ?callable $beforePublish = null, array &$versionStateCache = []): void
{
    _stattic_runtime_with_route_index_lock($privateRoot, static function () use ($privateRoot, $spaceId, $beforePublish, &$versionStateCache): void {
        // The overlay carries this Space's access state and route->version map,
        // and is what the serve path reads for both; it swaps before the route
        // pointer so a host that becomes reachable already has its access
        // answer on disk.
        _stattic_runtime_sync_space_overlay($privateRoot, $spaceId, $beforePublish);
        _stattic_runtime_publish_route_index($privateRoot, $beforePublish, $spaceId, $versionStateCache);
    });
    // A version's preview database and media go with its last hostname.
    require_once __DIR__ . '/../shared/spacepress-preview.php';
    $overlay = _stattic_runtime_current_space_overlay($privateRoot, $spaceId);
    $publishedVersions = $overlay['versions'] ?? [];
    _stattic_spacepress_preview_prune($privateRoot, $spaceId, $publishedVersions);
    if (function_exists('_stattic_runtime_prune_uploads_versions')) {
        _stattic_runtime_prune_uploads_versions($privateRoot, $spaceId, $publishedVersions);
    }
    if (function_exists('_stattic_runtime_prune_orphan_uploads_assets')) {
        _stattic_runtime_prune_orphan_uploads_assets($privateRoot);
    }
}

// Callers hold the index lock.
function _stattic_runtime_publish_route_index(string $privateRoot, ?callable $beforePublish = null, ?string $lockedSpaceId = null, array &$versionStateCache = []): void
{
    $contributions = [];
    foreach (_stattic_runtime_space_roots_strict($privateRoot) as $spaceRoot) {
        $contributionSpaceId = basename((string) $spaceRoot);
        if ($lockedSpaceId !== null && $contributionSpaceId === $lockedSpaceId) {
            $contributions[] = _stattic_runtime_space_index_contribution($privateRoot, $contributionSpaceId, $versionStateCache);
        } else {
            $contributions[] = _stattic_runtime_space_index_contribution($privateRoot, $contributionSpaceId);
        }
    }
    $index = _stattic_runtime_index_from_contributions($privateRoot, $contributions);
    $split = _stattic_runtime_split_route_index($index['hostnames'], $index['host_routes']);
    _stattic_runtime_write_route_index($privateRoot, $split['shards'], $split['wildcards'], $beforePublish);
}

// Read under the index lock: this is the read half of a read-modify-write.
// false = current.json exists but could not be read. The caller must abort,
// never treat it as gen 0.
function _stattic_runtime_read_route_pointer(string $privateRoot): array|false|null
{
    $pointer = _stattic_runtime_read_json($privateRoot . '/routes/current.json');
    if ($pointer === false) {
        return false;
    }
    return is_array($pointer) && is_int($pointer['gen'] ?? null) ? $pointer : null;
}

// Any unexpected on-disk SHAPE returns null. A failed include of an existing
// shard aborts instead: the shard's bytes are fine, this read is not.
function _stattic_runtime_read_route_shard(string $path): ?array
{
    $existing = include $path;
    if (!is_array($existing)) {
        clearstatcache(true, $path);
        if (!_sf_path_verifiably_absent($path)) {
            throw new RuntimeException('route index read failed: ' . $path);
        }
        return null;
    }
    if (
        !is_array($existing['hostnames'] ?? null)
        || !is_array($existing['host_routes'] ?? null)
        || !_stattic_runtime_route_entries_valid($existing['hostnames'], $existing['host_routes'])
    ) {
        return null;
    }
    return ['hostnames' => $existing['hostnames'], 'host_routes' => $existing['host_routes']];
}

function _stattic_runtime_space_index_contribution(string $privateRoot, string $spaceId, array &$versionStateCache = []): array
{
    $contribution = ['space_id' => $spaceId, 'hostnames' => [], 'routes' => [], 'canonical' => [], 'tombstones' => [], 'tombstone_reason' => null, 'tombstone_category' => null];
    $spaceRoot = _stattic_space_root($privateRoot, $spaceId);
    $routesConfig = _stattic_runtime_space_routing_doc($spaceRoot, 'intent', $spaceId);
    if ($routesConfig !== null) {
        // Safe to memoize: nothing writes pointers while a contribution is built.
        $routing = [];
        $routing['version_state'] = &$versionStateCache;
        foreach ($routesConfig['routes'] as $route) {
            if (!is_array($route)) {
                continue;
            }
            $compiled = _stattic_runtime_compile_route($privateRoot, $spaceId, $route, $routing);
            if (!is_array($compiled)) {
                continue;
            }
            if (!empty($compiled['host_route'])) {
                // Evaluated before user redirect rules; must return before
                // version/file metadata loads.
                $contribution['canonical'][$compiled['hostname']][] = $compiled['route'];
            } elseif (($compiled['route']['location'] ?? '/') === '/') {
                $contribution['hostnames'][$compiled['hostname']][] = $compiled['host_entry'];
            } else {
                $contribution['routes'][$compiled['hostname']][] = $compiled['route'];
            }
        }
    }
    $tombstoneConfig = _stattic_runtime_space_routing_doc($spaceRoot, 'tombstones', $spaceId);
    if ($tombstoneConfig !== null) {
        foreach ($tombstoneConfig['hostnames'] as $hostname) {
            if (is_string($hostname) && $hostname !== '') {
                $contribution['tombstones'][] = $hostname;
            }
        }
        $contribution['tombstone_metadata'] = $tombstoneConfig['hostname_metadata'] ?? [];
        $contribution['tombstone_reason'] = is_string($tombstoneConfig['reason'] ?? null) ? $tombstoneConfig['reason'] : null;
        $contribution['tombstone_category'] = is_string($tombstoneConfig['category'] ?? null) ? $tombstoneConfig['category'] : null;
    }
    return $contribution;
}

function _stattic_runtime_contribution_hostnames(array $contribution): array
{
    $hostnames = [];
    foreach (['hostnames', 'routes', 'canonical'] as $field) {
        foreach (array_keys($contribution[$field]) as $hostname) {
            $hostnames[(string) $hostname] = true;
        }
    }
    foreach ($contribution['tombstones'] as $hostname) {
        $hostnames[(string) $hostname] = true;
    }
    return array_keys($hostnames);
}

// The hostnames and per-host routes the index serves, in directory order. A
// tombstone replaces its Space's own live claim on that hostname: a takedown is
// authoritative at once.
function _stattic_runtime_index_from_contributions(string $privateRoot, array $contributions): array
{
    $hostnames = [];
    $hostRoutes = [];
    $hostCanonicalRoutes = [];
    foreach ($contributions as $contribution) {
        $tombstonedHostnames = array_fill_keys($contribution['tombstones'], true);
        foreach ($contribution['hostnames'] as $hostname => $entries) {
            if (isset($tombstonedHostnames[$hostname])) {
                continue;
            }
            foreach ($entries as $entry) {
                $hostnames[(string) $hostname] = $entry;
                if (!empty($entry['noindex'])) {
                    $hostRoutes[$hostname][] = _stattic_runtime_noindex_robots_route();
                }
            }
        }
        _stattic_runtime_append_contribution_routes($contribution['routes'], $hostRoutes, $tombstonedHostnames);
        _stattic_runtime_append_contribution_routes($contribution['canonical'], $hostCanonicalRoutes, $tombstonedHostnames);
    }
    foreach ($hostRoutes as &$routes) {
        usort($routes, static function ($left, $right): int {
            $leftLocation = is_array($left) ? (string) ($left['location'] ?? '/') : '/';
            $rightLocation = is_array($right) ? (string) ($right['location'] ?? '/') : '/';
            return strlen($rightLocation) <=> strlen($leftLocation) ?: strcmp($leftLocation, $rightLocation);
        });
    }
    unset($routes);
    // Host canonicalization redirects win over user redirect rules for the same host.
    foreach ($hostCanonicalRoutes as $hostname => $canonicalRoutes) {
        $hostRoutes[$hostname] = array_merge($canonicalRoutes, $hostRoutes[$hostname] ?? []);
    }
    // A host that only has sub-path routes (a pure redirect or proxy host) still
    // needs a hostnames entry: the serve path resolves the Space from there, and
    // with it the overlay that answers access. Without the entry it treats the
    // host as undeployed.
    $routingBySpace = [];
    foreach ($hostRoutes as $hostname => $routes) {
        if (isset($hostnames[$hostname])) {
            continue;
        }
        foreach ($routes as $route) {
            if (is_array($route) && is_string($route['space_id'] ?? null) && $route['space_id'] !== '') {
                $spaceId = $route['space_id'];
                $routingBySpace[$spaceId] ??= [];
                $hostnames[$hostname] = ['space_id' => $spaceId];
                $liveVersion = _stattic_runtime_published_route_version($privateRoot, $spaceId, 'live', $routingBySpace[$spaceId]);
                if ($liveVersion !== null && _stattic_runtime_admitted_binding_version(
                    $privateRoot, $spaceId, ['hostname' => $hostname],
                    ['version_id' => $liveVersion, 'route_name' => 'live'], $routingBySpace[$spaceId], true
                ) === null) {
                    // Keep the host-level actions. An empty route name prevents
                    // their new hostname from implicitly following `live`.
                    $hostnames[$hostname]['route_name'] = '';
                }
                break;
            }
        }
    }
    // Tombstones go last, once every live claim has its entry: another Space's
    // tombstone yields to a redirect-only host exactly as it yields to a served
    // one, while a Space's own tombstone still replaces its own claim.
    foreach ($contributions as $contribution) {
        foreach ($contribution['tombstones'] as $hostname) {
            _stattic_runtime_set_tombstone_host_entry(
                $hostnames,
                (string) $hostname,
                (string) $contribution['space_id'],
                isset($contribution['tombstone_metadata'][$hostname]) ? ($contribution['tombstone_metadata'][$hostname]['reason'] ?? null) : ($contribution['tombstone_reason'] ?? null),
                isset($contribution['tombstone_metadata'][$hostname]) ? ($contribution['tombstone_metadata'][$hostname]['category'] ?? null) : ($contribution['tombstone_category'] ?? null)
            );
        }
    }
    return ['hostnames' => $hostnames, 'host_routes' => $hostRoutes];
}

function _stattic_runtime_append_contribution_routes(array $routesByHost, array &$bucket, array $excludedHostnames = []): void
{
    foreach ($routesByHost as $hostname => $routes) {
        if (isset($excludedHostnames[$hostname])) {
            continue;
        }
        foreach ($routes as $route) {
            $routeAction = is_array($route) && is_array($route['route_action'] ?? null) ? $route['route_action'] : null;
            if (
                is_array($routeAction)
                && ($routeAction['action'] ?? null) === 'proxy'
                && isset($routeAction['response_headers']['X-Robots-Tag'])
            ) {
                $bucket[$hostname][] = _stattic_runtime_noindex_robots_route();
            }
            $bucket[$hostname][] = $route;
        }
    }
}

function _stattic_runtime_noindex_robots_route(): array
{
    return [
        'route_action' => [
            'action' => 'robots_txt',
            'body' => STATTIC_NOINDEX_ROBOTS_BODY,
            'content_type' => 'text/plain; charset=utf-8',
            'cache_control' => 'public, max-age=0, s-maxage=300, must-revalidate',
            'methods' => ['GET', 'HEAD'],
        ],
        'location' => '/robots.txt',
    ];
}

function _stattic_runtime_compile_route(string $privateRoot, string $spaceId, array $route, array &$routing = []): ?array
{
    $hostname = is_string($route['hostname'] ?? null) ? $route['hostname'] : '';
    $target = is_array($route['target'] ?? null) ? $route['target'] : [];
    if ($hostname === '') {
        return null;
    }
    $location = _stattic_runtime_route_path_prefix($route);
    $hostAction = null;
    if (($target['type'] ?? null) === 'host_redirect') {
        $status = (int) ($target['status'] ?? 0);
        if (
            !is_string($target['destination'] ?? null)
            || !_stattic_runtime_redirect_target_safe($target['destination'], 'redirect')
            || !in_array($status, [301, 302, 307, 308], true)
        ) {
            return null;
        }
        // A host redirect answers every visitor method, like a path redirect:
        // 307/308 exist so a POST can be replayed at the canonical host, and a
        // 405 here would make the chosen status meaningless.
        $hostAction = [
            'action' => 'redirect',
            'destination' => (string) $target['destination'],
            'status' => $status,
            'cache_control' => STATTIC_DEFAULT_EDGE_CACHE_CONTROL,
            'methods' => STATTIC_VISITOR_METHODS,
        ];
    } elseif (($target['type'] ?? null) === 'host_proxy') {
        if (!is_string($target['upstream'] ?? null)) {
            return null;
        }
        $hostAction = [
            'action' => 'proxy',
            'upstream' => (string) $target['upstream'],
            'target_prefix' => '/',
            'methods' => STATTIC_VISITOR_METHODS,
            'headers' => [],
            'forwardHeaders' => [],
            'bodySizeLimitBytes' => 10485760,
            'timeoutSeconds' => 30,
            'connectTimeoutSeconds' => 10,
        ];
        if (!empty($route['options']['noindex'])) {
            $hostAction['response_headers'] = ['X-Robots-Tag' => 'noindex, nofollow'];
        }
    }
    if ($hostAction !== null) {
        return [
            'hostname' => $hostname,
            'host_route' => true,
            'route' => [
                'route_action' => $hostAction,
                'space_id' => $spaceId,
                'location' => $location,
            ],
        ];
    }
    $resolved = _stattic_runtime_resolve_route_target($privateRoot, $spaceId, $target, $routing);
    if ($resolved === null) {
        return null;
    }
    $versionId = _stattic_runtime_admitted_binding_version($privateRoot, $spaceId, $route, $resolved, $routing, true);
    if ($versionId === null || !($routing['has_root'][$versionId] ??= is_file(
        _stattic_version_root($privateRoot, $spaceId, $versionId) . '/' . STATTIC_RUNTIME_VERSION_ROOT_POINTER_FILE
    ))) {
        return null;
    }
    $entry = [
        'route_action' => [
            'action' => 'serve',
            'version_id' => $versionId,
            'space_id' => $spaceId,
            'target_prefix' => (($route['mount'] ?? 'strip_prefix') === 'preserve_path') ? $location : '/',
        ],
        'space_id' => $spaceId,
        'location' => $location,
    ];
    // Contracts §3: the shard maps host -> {space_id, version_id | route_action}
    // plus the few flags that decide which version and which robots policy.
    // Access fields (`runtime_config`, `admission`, `entitlements`) live in the
    // Space overlay, so an access change swaps one overlay instead of rewriting
    // every shard that names the Space.
    return [
        'hostname' => $hostname,
        'route' => $entry,
        'host_entry' => [
            'space_id' => $spaceId,
            // A route-following host records the route and resolves it through
            // the overlay instead.
            'version_id' => ($target['type'] ?? null) === 'version' ? $versionId : null,
            'route_name' => is_string($resolved['route_name'] ?? null) ? $resolved['route_name'] : null,
            'immutable' => ($target['type'] ?? null) === 'version',
            'noindex' => !empty($route['options']['noindex']),
        ],
    ];
}

// FAIL CLOSED: an absent or malformed doc returns every entitlement false. A
// lagging sync may only withhold a capability, never grant an unconfirmed one.
function _stattic_runtime_stored_entitlements(string $privateRoot, string $spaceId): array
{
    $stored = _stattic_runtime_read_json_strict(_stattic_space_root($privateRoot, $spaceId) . '/entitlements.json');
    if (!is_array($stored) || !is_array($stored['entitlements'] ?? null)) {
        return ['externalProxy' => false];
    }
    return ['externalProxy' => !empty($stored['entitlements']['externalProxy'])];
}

function _stattic_runtime_resolve_route_target(string $privateRoot, string $spaceId, array $target, array &$routing): ?array
{
    if ($spaceId === '') {
        return null;
    }
    $type = is_string($target['type'] ?? null) ? $target['type'] : '';
    if ($type === 'version') {
        if (!is_string($target['version_id'] ?? null)) {
            return null;
        }
        return ['version_id' => _stattic_runtime_id($target['version_id'], 'version_id')];
    }
    if ($type === 'route') {
        $routeName = is_string($target['route_name'] ?? null) ? _stattic_runtime_id($target['route_name'], 'route_name') : 'production';
        if (!array_key_exists($routeName, $routing['targets'] ?? [])) {
            $pointer = _stattic_runtime_read_json_strict(_stattic_route_pointer_path($privateRoot, $spaceId, $routeName));
            $routing['targets'][$routeName] = is_string($pointer['version_id'] ?? null)
                ? ['version_id' => $pointer['version_id'], 'route_name' => $routeName]
                : null;
        }
        return $routing['targets'][$routeName];
    }
    return null;
}

function _stattic_runtime_cached_version_finalize_state(string $privateRoot, string $spaceId, string $versionId, array &$routing): string
{
    return $routing['version_state']['finalize'][$spaceId][$versionId]
        ??= _stattic_version_finalize_state(_stattic_version_root($privateRoot, $spaceId, $versionId));
}

function _stattic_runtime_cached_version_admission(string $privateRoot, string $spaceId, string $versionId, array &$routing): string
{
    if (isset($routing['version_state']['admission'][$spaceId][$versionId])) {
        return $routing['version_state']['admission'][$spaceId][$versionId];
    }
    $state = _stattic_runtime_cached_version_finalize_state($privateRoot, $spaceId, $versionId, $routing);
    return $routing['version_state']['admission'][$spaceId][$versionId] = $state === 'unrecorded'
        && _stattic_version_functions_routes_state(_stattic_version_root($privateRoot, $spaceId, $versionId)) !== 'ready'
        ? 'dispatch_unknown'
        : $state;
}

function _stattic_runtime_published_route_version(string $privateRoot, string $spaceId, string $routeName, array &$routing): ?string
{
    $routing['published_versions'] ??= _stattic_runtime_current_space_overlay($privateRoot, $spaceId)['versions'] ?? [];
    $version = $routing['published_versions'][$routeName] ?? null;
    return is_string($version) ? $version : null;
}

// A held route can keep its published bindings. Both the hostname index and
// (for route-following hosts) the overlay must already name that binding.
function _stattic_runtime_admitted_binding_version(string $privateRoot, string $spaceId, array $route, array $resolved, array &$routing, bool $publishing = false): ?string
{
    $desiredVersion = $resolved['version_id'];
    $routeName = $resolved['route_name'] ?? null;
    // For a direct version binding with no post-finalize.json, both
    // 'unrecorded' and 'dispatch_unknown' admit the version whenever the
    // published route index already carries that binding. Checking the cached
    // route shard first avoids reading and JSON-decoding multi-MB metadata.json
    // files for thousands of historical versions under the space write lock.
    if (
        $routeName === null
        && _stattic_runtime_cached_version_finalize_state($privateRoot, $spaceId, $desiredVersion, $routing) === 'unrecorded'
        && _stattic_runtime_index_has_binding($privateRoot, $spaceId, $route, null, $desiredVersion, $routing)
    ) {
        return $desiredVersion;
    }
    $desiredState = _stattic_runtime_cached_version_admission($privateRoot, $spaceId, $desiredVersion, $routing);
    $held = in_array($desiredState, ['pending', 'dispatch_unknown'], true);
    $location = _stattic_runtime_route_path_prefix($route);
    $version = $desiredVersion;
    if ($routeName !== null && ($held || ($publishing && $location === '/'))) {
        $version = _stattic_runtime_published_route_version($privateRoot, $spaceId, $routeName, $routing);
        if ($version === null) {
            return null;
        }
    }
    $state = _stattic_runtime_cached_version_admission($privateRoot, $spaceId, $version, $routing);
    if (!$publishing && $state === 'pending') {
        return null;
    }
    if (!$held && !in_array($state, ['pending', 'dispatch_unknown'], true)) {
        return $version;
    }
    return _stattic_runtime_index_has_binding($privateRoot, $spaceId, $route, $routeName, $version, $routing) ? $version : null;
}

function _stattic_runtime_index_has_binding(string $privateRoot, string $spaceId, array $route, ?string $routeName, string $versionId, array &$routing): bool
{
    if (!array_key_exists('index', $routing)) {
        $routing['index'] = _stattic_runtime_read_route_pointer($privateRoot);
        if ($routing['index'] === false) {
            throw new RuntimeException('Runtime route index is unavailable.');
        }
    }
    $pointer = $routing['index'];
    $hostname = $route['hostname'];
    $name = str_contains($hostname, '*')
        ? ($pointer['wildcards'] ?? null)
        : ($pointer['shards'][_stattic_runtime_route_host_shard($hostname)] ?? null);
    if (is_string($name)) {
        if (!array_key_exists($name, $routing['shards'] ?? [])) {
            $routing['shards'][$name] = _stattic_v4_include_artifact($privateRoot . '/routes/' . $name);
        }
        $shard = $routing['shards'][$name];
    } else {
        $shard = null;
    }
    if ($shard === false) {
        throw new RuntimeException('Runtime route shard is unavailable.');
    }
    $entry = $shard['hostnames'][$hostname] ?? null;
    if (($entry['space_id'] ?? null) !== $spaceId || isset($entry['route_action'])) {
        return false;
    }
    $location = _stattic_runtime_route_path_prefix($route);
    if ($location === '/') {
        return $routeName === null
            ? ($entry['version_id'] ?? null) === $versionId
            : ($entry['route_name'] ?? 'live') === $routeName && !isset($entry['version_id']);
    }
    $targetPrefix = ($route['mount'] ?? null) === 'preserve_path' ? $location : '/';
    foreach ($shard['host_routes'][$hostname] ?? [] as $mounted) {
        $action = $mounted['route_action'] ?? [];
        if (($mounted['space_id'] ?? null) === $spaceId && ($mounted['location'] ?? null) === $location
            && ($action['action'] ?? null) === 'serve' && ($action['version_id'] ?? null) === $versionId
            && ($action['target_prefix'] ?? null) === $targetPrefix) {
            return true;
        }
    }
    return false;
}

function _stattic_runtime_set_tombstone_host_entry(array &$hostnames, string $hostname, string $spaceId, ?string $reason = null, ?string $category = null): void
{
    $existing = $hostnames[$hostname] ?? null;
    if (is_array($existing) && !isset($existing['route_action']) && ($existing['space_id'] ?? null) !== $spaceId) {
        // A directory left behind by a deleted Space keeps its tombstones. They
        // never replace a hostname the box's Space serves now.
        return;
    }
    $variant = _stattic_runtime_tombstone_variant($reason, $category);
    $action = [
        'action' => 'tombstone',
        'status' => $variant['status'],
        'cache_control' => $variant['cache_control'],
        'space_id' => $spaceId,
        // Serving selects the tombstone body/headers from this page_id (C10).
        'page_id' => $variant['page_id'],
        'methods' => STATTIC_VISITOR_METHODS,
    ];
    $hostnames[$hostname] = [
        'space_id' => $spaceId,
        'route_action' => $action,
        // CSAM must not advertise a noindex tag. It leaks that the host exists.
        'noindex' => (STATTIC_TOMBSTONE_VARIANTS[$variant['page_id']]['robots'] ?? true),
    ];
}

// Variant table C10: CSAM matches the undeployed page (no signal the host ever
// existed). Category wins over reason; unknown values degrade to the generic page.
function _stattic_runtime_tombstone_variant(?string $reason, ?string $category): array
{
    $key = is_string($category) && $category !== '' ? strtolower($category) : (is_string($reason) ? strtolower($reason) : '');
    $pageId = match ($key) {
        'csam' => 'tombstone-csam',
        'version_deleted' => 'tombstone-version-deleted',
        'copyright', 'dmca' => 'tombstone-dmca',
        'tenant_suspended', 'account_suspended', 'site_suspended', 'usage_limit' => 'tombstone-suspended',
        default => 'tombstone-generic',
    };
    return [
        'page_id' => $pageId,
        'status' => STATTIC_TOMBSTONE_VARIANTS[$pageId]['status'],
        'cache_control' => STATTIC_TOMBSTONE_VARIANTS[$pageId]['cache_control'],
    ];
}

function _stattic_runtime_route_host_shard(string $hostname): string
{
    return substr(hash('sha256', $hostname), 0, 2);
}

function _stattic_runtime_split_route_index(array $hostnames, array $hostRoutes): array
{
    $shards = [];
    $wildcards = ['hostnames' => [], 'host_routes' => []];
    foreach (['hostnames' => $hostnames, 'host_routes' => $hostRoutes] as $field => $entries) {
        foreach ($entries as $hostname => $value) {
            if (!is_string($hostname)) {
                continue;
            }
            // D49: any label may be `*`, so a pattern is a wildcard when it
            // contains one anywhere, not only as a leading `*.`.
            if (str_contains($hostname, '*')) {
                $wildcards[$field][$hostname] = $value;
                continue;
            }
            $shard = _stattic_runtime_route_host_shard($hostname);
            $shards[$shard] ??= ['hostnames' => [], 'host_routes' => []];
            $shards[$shard][$field][$hostname] = $value;
        }
    }
    return ['shards' => $shards, 'wildcards' => $wildcards];
}

// Contracts §3. Shards are immutable and content-addressed, so an unchanged
// shard keeps its name across pointer writes and nothing is hardlinked, copied
// or pruned by age. `gen` is a monotonically increasing int that counts REAL
// index changes: an identical index skips the write below, so gen does not
// move for no-op regenerations (overlay-only activations included).
// Associative key order is serialization; list order and scalar types are serving state.
function _stattic_runtime_projection_equal(mixed $before, mixed $after): bool
{
    if (!is_array($before) || !is_array($after)) {
        return $before === $after;
    }
    if (count($before) !== count($after) || array_is_list($before) !== array_is_list($after)) {
        return false;
    }
    foreach ($before as $key => $value) {
        if (!array_key_exists($key, $after) || !_stattic_runtime_projection_equal($value, $after[$key])) {
            return false;
        }
    }
    return true;
}

/** @return list<string> */
function _stattic_runtime_index_changed_hostnames(string $privateRoot, ?array $before, array $after): array
{
    $oldFiles = is_array($before['shards'] ?? null) ? $before['shards'] : [];
    $newFiles = $after['shards'];
    $oldFiles['wildcards'] = $before['wildcards'] ?? null;
    $newFiles['wildcards'] = $after['wildcards'];
    $changed = [];
    foreach (array_unique([...array_keys($oldFiles), ...array_keys($newFiles)]) as $key) {
        $oldName = $oldFiles[$key] ?? null;
        $newName = $newFiles[$key] ?? null;
        if ($oldName === $newName) {
            continue;
        }
        $old = is_string($oldName) && is_file($privateRoot . '/routes/' . $oldName)
            ? _stattic_runtime_read_route_shard($privateRoot . '/routes/' . $oldName) : null;
        $new = is_string($newName) ? _stattic_runtime_read_route_shard($privateRoot . '/routes/' . $newName) : null;
        $hostnames = array_keys(($old['hostnames'] ?? []) + ($old['host_routes'] ?? [])
            + ($new['hostnames'] ?? []) + ($new['host_routes'] ?? []));
        foreach ($hostnames as $hostname) {
            if (!_stattic_runtime_projection_equal(
                [$old['hostnames'][$hostname] ?? null, $old['host_routes'][$hostname] ?? []],
                [$new['hostnames'][$hostname] ?? null, $new['host_routes'][$hostname] ?? []]
            )) {
                $changed[(string) $hostname] = true;
            }
        }
    }
    return array_keys($changed);
}

/**
 * Hostnames the current route index answers, for one Space or for all of them.
 *
 * @return list<string>
 */
function _stattic_runtime_route_index_hostnames(string $privateRoot, ?string $spaceId = null): array
{
    $pointer = _stattic_runtime_read_route_pointer($privateRoot);
    if ($pointer === false) {
        throw new RuntimeException('route index read failed: ' . $privateRoot . '/routes/current.json');
    }
    if (!is_array($pointer)) {
        return [];
    }
    $names = [...array_values(is_array($pointer['shards'] ?? null) ? $pointer['shards'] : []), $pointer['wildcards'] ?? null];
    $hostnames = [];
    foreach ($names as $name) {
        $shard = is_string($name) ? _stattic_runtime_read_route_shard($privateRoot . '/routes/' . $name) : null;
        if ($shard === null) {
            continue;
        }
        foreach ($shard['hostnames'] as $hostname => $entry) {
            if ($spaceId === null || ($entry['space_id'] ?? null) === $spaceId) {
                $hostnames[(string) $hostname] = true;
            }
        }
        foreach ($shard['host_routes'] as $hostname => $routes) {
            foreach ($routes as $route) {
                if ($spaceId === null || ($route['space_id'] ?? null) === $spaceId) {
                    $hostnames[(string) $hostname] = true;
                }
            }
        }
    }
    return array_keys($hostnames);
}

/** @return list<string> */
function _stattic_runtime_overlay_hostnames(string $privateRoot, string $spaceId): array
{
    return array_values(array_unique([
        ..._stattic_runtime_contribution_hostnames(_stattic_runtime_space_index_contribution($privateRoot, $spaceId)),
        ..._stattic_runtime_route_index_hostnames($privateRoot, $spaceId),
    ]));
}

function _stattic_runtime_write_route_index(string $privateRoot, array $shards, array $wildcards, ?callable $beforePublish = null): void
{
    $routesRoot = $privateRoot . '/routes';
    $previous = _stattic_runtime_read_route_pointer($privateRoot);
    if ($previous === false) {
        // Never treat a failed read of an existing pointer as generation zero:
        // that resets `gen` and loses previous.json's grace set.
        throw new RuntimeException('route index read failed: ' . $routesRoot . '/current.json');
    }

    $previousShards = is_array($previous) && is_array($previous['shards'] ?? null) ? $previous['shards'] : [];
    $manifest = [];
    foreach ($shards as $shard => $contents) {
        $shard = (string) $shard;
        $hostnames = is_array($contents['hostnames'] ?? null) ? $contents['hostnames'] : [];
        $hostRoutes = is_array($contents['host_routes'] ?? null) ? $contents['host_routes'] : [];
        if ($hostnames === [] && $hostRoutes === []) {
            continue;
        }
        $manifest[$shard] = _stattic_runtime_route_shard_file($routesRoot, $previousShards[$shard] ?? null, 'hosts-' . $shard, $hostnames, $hostRoutes);
    }
    ksort($manifest);

    $wildcardHostnames = is_array($wildcards['hostnames'] ?? null) ? $wildcards['hostnames'] : [];
    $wildcardRoutes = is_array($wildcards['host_routes'] ?? null) ? $wildcards['host_routes'] : [];
    $hasWildcards = $wildcardHostnames !== [] || $wildcardRoutes !== [];
    $wildcardsFile = _stattic_runtime_route_shard_file($routesRoot, is_array($previous) ? ($previous['wildcards'] ?? null) : null, 'wildcards', $wildcardHostnames, $wildcardRoutes);

    // Content-addressed names make this a content comparison: an identical
    // index skips the whole write. Gen stays put and previous.json keeps its
    // true predecessor. (Same rule the overlay writer already follows.)
    if (
        is_array($previous)
        && ($previous['schema'] ?? null) === STATTIC_RUNTIME_ARTIFACT_SCHEMA
        && (bool) ($previous['has_wildcards'] ?? false) === $hasWildcards
        && ($previous['shards'] ?? null) == $manifest
        && ($previous['wildcards'] ?? null) === $wildcardsFile
    ) {
        return;
    }

    $pointer = [
        'schema' => STATTIC_RUNTIME_ARTIFACT_SCHEMA,
        'gen' => is_array($previous) ? ((int) $previous['gen']) + 1 : 1,
        'has_wildcards' => $hasWildcards,
        'shards' => $manifest,
        'wildcards' => $wildcardsFile,
    ];

    // Replays can repair a stale projection. Persist their invalidation before
    // either pointer changes; an identical index leaves warm caches alone.
    if ($beforePublish !== null) {
        $beforePublish(_stattic_runtime_index_changed_hostnames($privateRoot, $previous, $pointer));
    }

    // previous.json is written BEFORE the swap, not after: it names the
    // superseded shards that requests already mid-flight are still reading.
    // Superseded shards are never deleted.
    if (is_array($previous)) {
        _sf_json_write($routesRoot . '/previous.json', $previous);
    }
    _sf_json_write($routesRoot . '/current.json', $pointer);
}

// The file a pointer names for one shard. A shard whose content the previous
// pointer already serves keeps that name, so `gen` moves only when an entry
// changed: an engine that built the same entries in another key order, or
// rendered them to different bytes, wrote a different content address.
function _stattic_runtime_route_shard_file(string $routesRoot, mixed $previousName, string $base, array $hostnames, array $hostRoutes): string
{
    $name = 'shards/' . _stattic_runtime_write_route_shard($base, $routesRoot . '/shards', $hostnames, $hostRoutes);
    if (!is_string($previousName) || $previousName === $name || !is_file($routesRoot . '/' . $previousName)) {
        return $name;
    }
    $existing = _stattic_runtime_read_route_shard($routesRoot . '/' . $previousName);
    return $existing !== null && _stattic_runtime_projection_equal($existing, ['hostnames' => $hostnames, 'host_routes' => $hostRoutes])
        ? $previousName
        : $name;
}

function _stattic_runtime_write_route_shard(string $base, string $shardsRoot, array $hostnames, array $hostRoutes): string
{
    $payload = ['hostnames' => $hostnames, 'host_routes' => $hostRoutes];
    // Validate before the bytes become addressable: a shard is immutable, so a
    // malformed one would be served until the next mutation happened to replace
    // the pointer that names it.
    if (!_stattic_runtime_route_entries_valid($hostnames, $hostRoutes)) {
        _stattic_runtime_route_index_validation_failed($base);
    }
    return _sf_php_artifact_write($shardsRoot, $base, _sf_php_artifact_source($payload));
}


// ---------------------------------------------------------------------------
// Space overlay (contracts §4)
// ---------------------------------------------------------------------------

// The control plane's public-exposure descriptor, validated. This is THE
// authority on whether an anonymous response may be public; the runtime never
// re-derives it. Shape mirrors packages/common
// `runtimePublicExposureDescriptorSchema` (and admin/management.php's
// `_stattic_runtime_public_exposure_descriptor`, which validates the same
// document on the way in).
function _stattic_runtime_overlay_public_exposure(array $config): ?array
{
    $descriptor = $config['public_exposure'] ?? null;
    if (
        !is_array($descriptor)
        || !is_int($descriptor['v'] ?? null)
        || $descriptor['v'] < 1
        || !is_bool($descriptor['public'] ?? null)
    ) {
        return null;
    }
    return $descriptor;
}

/**
 * Whether any unbranched Public Grant opens a page, fences aside: the
 * compiled public index (which already left out an unclaimed Space's config
 * Grants), the same rule as the control plane's exposure descriptor
 * (runtime/public-exposure.ts) without its fence term.
 */
function _stattic_runtime_access_rules_public(?array $grantIndex): bool
{
    $public = is_array($grantIndex['public'] ?? null) ? $grantIndex['public'] : [];
    $compiled = [
        ...(is_array($public['fallback'] ?? null) ? $public['fallback'] : []),
        ...array_merge([], ...array_values(is_array($public['by_first_segment'] ?? null) ? $public['by_first_segment'] : [])),
    ];
    foreach ($compiled as $grant) {
        if (
            is_array($grant)
            && in_array('page.view', is_array($grant['capabilities'] ?? null) ? $grant['capabilities'] : [], true)
            && ($grant['target']['kind'] ?? null) !== 'branch'
        ) {
            return true;
        }
    }
    return false;
}

// `open` = "this Space can be served to everyone, for every host it answers on,
// without loading access-rules.php at all". Two independent things must hold,
// because either alone leaks:
//
//  1. the control plane's public-exposure descriptor says `public` (the
//     authority, never a grant count, never a guess), and no serving fence is
//     up; and
//  2. the compiled projection structurally admits everything anonymously for
//     every target this Space can present. That is the compiler's own
//     `unconditionalTargets` verdict (access-rules.php
//     _stattic_compile_authorization_grant_index), never re-derived here from
//     grant fields. The descriptor's `public` only means "SOME anonymous
//     response here is public": a Space whose public Grant covers `/docs/**`
//     sets it too, and skipping enforcement for it would publish the rest.
//
// Target algebra (access-rules.php `_stattic_grant_target`): a production/live
// host is `live`, any other route name is `branch`, a version-pinned host is
// `version` (matched by an `all_versions` selector). Branch targets are named
// individually and can appear at any time, so a Space with any non-live route
// is never provably open. Anything unproven takes the enforcement lane, which
// still admits anonymously and keeps its shared-cache policy. The cost of being
// wrong here is one `require`, the cost of being wrong the other way is the
// whole Space.
function _stattic_runtime_overlay_open(
    array $config,
    ?array $authorization,
    ?array $grantIndex,
    string $fence,
    array $versions
): bool {
    $exposure = _stattic_runtime_overlay_public_exposure($config);
    if (
        $exposure === null
        || $exposure['public'] !== true
        || $fence !== 'none'
        || $authorization === null
        || $grantIndex === null
    ) {
        return false;
    }
    foreach (array_keys($versions) as $routeName) {
        if ($routeName !== 'production' && $routeName !== 'live') {
            return false;
        }
    }
    $unconditional = is_array($grantIndex['unconditionalTargets'] ?? null)
        ? $grantIndex['unconditionalTargets']
        : [];
    // Frame paths need access-rules.php even when their page bytes are public:
    // it projects the exact Link-owned parent origins into CSP without adding a
    // token, cookie, Vary value, or private cache policy.
    if (($grantIndex['hasFrameLinks'] ?? false) === true) {
        return false;
    }
    return ($unconditional['live'] ?? null) === true
        && ($unconditional['all_versions'] ?? null) === true;
}

// A tag body above this rides the CAS instead of the overlay. The overlay is
// an opcached PHP array included on EVERY request this Space serves, so a
// megabyte of tag JavaScript in it is a megabyte of opcache and a megabyte of
// array-building per request. The CAS pays for it only on the SDK lane.
const STATTIC_RUNTIME_SDK_INLINE_BODY_MAX = 32768;

// ONE SDK section (contracts §4). The control plane sends `sdk` on the route
// config; this is where its body is placed and where the section the serve
// path reads is shaped. Absent/invalid means no SDK projection at all, which
// the serve path renders as an inert loader, never as a failure.
// `plan` (shared/injection-plan.php) rides the section beside `injection`, and
// both rebuilds of it (the route PUT here and the overlay below) keep it.
function _stattic_runtime_sdk_plan_field(array $sdk): array
{
    require_once __DIR__ . '/../shared/injection-plan.php';
    $plan = _stattic_injection_plan_section($sdk['plan'] ?? null);
    return $plan === null ? [] : ['plan' => $plan];
}

function _stattic_runtime_overlay_sdk_section(string $privateRoot, string $spaceId, mixed $sdk): ?array
{
    if (!is_array($sdk) || !is_array($sdk['config'] ?? null)) {
        return null;
    }
    $section = [
        'revision' => is_string($sdk['revision'] ?? null) && $sdk['revision'] !== ''
            ? $sdk['revision']
            : null,
        'config' => $sdk['config'],
    ] + (is_bool($sdk['injection'] ?? null) ? ['injection' => $sdk['injection']] : [])
        + _stattic_runtime_sdk_plan_field($sdk);
    $body = is_string($sdk['body'] ?? null) && $sdk['body'] !== '' ? $sdk['body'] : null;
    if ($body === null) {
        return $section;
    }
    if (strlen($body) <= STATTIC_RUNTIME_SDK_INLINE_BODY_MAX) {
        return $section + ['body' => $body];
    }
    // Content-addressed by the same rule as every other blob, so an unchanged
    // release rewrites nothing and the overlay's own content hash is stable.
    // Hold CAS-GC LOCK_SH and refresh ctime on resident adoption so cleanup
    // Phase 2 cannot unlink an adopted SDK blob before the overlay publishes.
    $sha = hash('sha256', $body);
    require_once __DIR__ . '/../shared/storage.php';
    require_once __DIR__ . '/../shared/lock.php';
    _stattic_space_cas_gc_lock_with(
        $privateRoot,
        $spaceId,
        LOCK_SH,
        STATTIC_LOCK_WAIT,
        static function (): never {
            throw new StatticRuntimePrivateStorageUnavailable('Could not acquire CAS GC lock for overlay SDK blob.');
        },
        static function () use ($privateRoot, $spaceId, $sha, $body): void {
            if (_stattic_runtime_blob_has($privateRoot, $spaceId, $sha)) {
                _stattic_runtime_blob_touch_ctime(_stattic_runtime_blob_path($privateRoot, $spaceId, $sha));
                return;
            }
            $staging = $privateRoot . '/runtime/blob-staging';
            _stattic_runtime_mkdir($staging);
            $tmp = $staging . '/space+' . _stattic_runtime_id($spaceId, 'space_id') . '+sdk+' . bin2hex(random_bytes(12)) . '.tmp';
            if (!_sf_atomic_put($tmp, $body, false)) {
                _stattic_runtime_route_index_validation_failed('overlay');
            }
            _stattic_runtime_blob_put($privateRoot, $spaceId, $tmp, $sha);
        },
    );
    return $section + ['body_sha256' => $sha, 'body_len' => strlen($body)];
}

function _stattic_runtime_stored_space_config(string $spaceRoot): array
{
    return (_stattic_runtime_space_routing_doc($spaceRoot, 'config') ?? ['config' => []])['config'];
}

// [access generation, session version] of a route config. Both only grow, so
// comparing the tuples orders two configs of the same Space.
function _stattic_runtime_space_config_access_tuple(array $config): array
{
    $authorization = is_array($config['authorization'] ?? null) ? $config['authorization'] : [];
    return [
        is_int($authorization['generation'] ?? null) ? $authorization['generation'] : 0,
        is_int($authorization['sessionVersion'] ?? null) ? $authorization['sessionVersion'] : 0,
    ];
}

// Explicit repair may reconstruct missing bytes when the existing pointer
// identifies their exact content. A source edit cannot authorize a new pointer.
// Runs under per-Space CAS-GC LOCK_SH so any resident SDK body CAS blob adopted
// while projecting the overlay stays pinned until the overlay file is written.
function _stattic_runtime_repair_space_overlay(string $privateRoot, string $spaceId): void
{
    require_once __DIR__ . '/../shared/lock.php';
    _stattic_space_cas_gc_lock_with(
        $privateRoot,
        $spaceId,
        LOCK_SH,
        STATTIC_LOCK_WAIT,
        static function (): never {
            throw new StatticRuntimePrivateStorageUnavailable('Could not acquire CAS GC lock for Space overlay repair.');
        },
        static function () use ($privateRoot, $spaceId): void {
            $spaceRoot = _stattic_space_root($privateRoot, $spaceId);
            $pointer = _sf_pointer_read('space:' . $spaceId, $spaceRoot . '/space.json')['value'];
            $name = $pointer['overlay'] ?? null;
            if (!_stattic_v4_schema_valid($pointer['schema'] ?? null) || !is_string($name)
                || preg_match('~^overlays/overlay-[0-9a-f]{16}\.php$~D', $name) !== 1
                || is_file($spaceRoot . '/' . $name) || !_sf_path_verifiably_absent($spaceRoot . '/' . $name)) {
                _stattic_runtime_sync_space_overlay($privateRoot, $spaceId);
                return;
            }

            $overlay = _stattic_runtime_project_space_overlay($privateRoot, $spaceId, null, true);
            $source = _sf_php_artifact_source(['schema' => STATTIC_RUNTIME_ARTIFACT_SCHEMA] + $overlay);
            if ('overlays/' . _sf_php_artifact_name('overlay', $source) !== $name) {
                throw new StatticRuntimePrivateStorageUnavailable('The published Space overlay cannot be reconstructed.');
            }
            _sf_php_artifact_write($spaceRoot . '/overlays', 'overlay', $source);
        },
    );
}

// Everything access-shaped about a Space, in one artifact the serve path
// includes after the host shard. Rebuilt from the Space's own state, so every
// mutation that already calls _stattic_runtime_update_route_index refreshes it
// without the management lane having to know it exists.
function _stattic_runtime_sync_space_overlay(string $privateRoot, string $spaceId, ?callable $beforePublish = null): void
{
    $spaceRoot = _stattic_space_root($privateRoot, $spaceId);
    if (!is_dir($spaceRoot)) {
        return;
    }

    require_once __DIR__ . '/../shared/lock.php';
    _stattic_space_cas_gc_lock_with(
        $privateRoot,
        $spaceId,
        LOCK_SH,
        STATTIC_LOCK_WAIT,
        static function (): never {
            throw new StatticRuntimePrivateStorageUnavailable('Could not acquire CAS GC lock for Space overlay sync.');
        },
        static function () use ($privateRoot, $spaceId, $beforePublish): void {
            $previousOverlay = _stattic_runtime_current_space_overlay($privateRoot, $spaceId);
            $overlay = _stattic_runtime_project_space_overlay($privateRoot, $spaceId, $previousOverlay);
            _stattic_runtime_write_space_overlay($privateRoot, $spaceId, $overlay, $beforePublish);
        },
    );
}

function _stattic_runtime_project_space_overlay(string $privateRoot, string $spaceId, ?array $previousOverlay, bool $reconstructPublished = false): array
{
    $spaceRoot = _stattic_space_root($privateRoot, $spaceId);
    $versions = [];
    $production = null;
    $productionHeld = false;
    $routing = [];
    foreach (_stattic_runtime_directory_entries_strict($spaceRoot . '/routes') as $pointerPath) {
        if (!str_ends_with($pointerPath, '.json')) {
            continue;
        }
        $pointer = _stattic_runtime_read_json_strict($pointerPath);
        if (
            !is_array($pointer)
            || !is_string($pointer['route_name'] ?? null)
            || !is_string($pointer['version_id'] ?? null)
        ) {
            throw new RuntimeException('runtime route pointer is invalid: ' . $pointerPath);
        }
        $routeName = $pointer['route_name'];
        $versionId = $pointer['version_id'];
        $publishedVersion = $previousOverlay['versions'][$routeName] ?? null;
        if (!$reconstructPublished && $versionId !== $publishedVersion && in_array(
            _stattic_runtime_cached_version_admission($privateRoot, $spaceId, $versionId, $routing),
            ['pending', 'dispatch_unknown'],
            true
        )) {
            // Changing the overlay changes what existing hosts serve, even if
            // the index never moves. A source pointer can survive a failed PUT.
            if (is_string($publishedVersion)) {
                $versions[$routeName] = $publishedVersion;
            }
            $productionHeld = $productionHeld || $routeName === 'production';
            continue;
        }
        $versions[$routeName] = $versionId;
        if ($routeName === 'production') {
            $production = $pointer;
        }
    }
    // `live` is the name the shard uses when a host follows the Space's current
    // version without naming a route.
    if (!isset($versions['live']) && isset($versions['production'])) {
        $productionVersion = $versions['production'];
        if ($reconstructPublished || ($previousOverlay['versions']['live'] ?? null) === $productionVersion || !in_array(
            _stattic_runtime_cached_version_admission($privateRoot, $spaceId, $productionVersion, $routing),
            ['pending', 'dispatch_unknown'],
            true
        )) {
            $versions['live'] = $productionVersion;
        }
    }
    ksort($versions);

    if ($productionHeld && is_string($previousOverlay['versions']['production'] ?? null)) {
        // The unpublished production pointer also carries the candidate's
        // access config. Keep the incumbent's projection until it can switch.
        $previousOverlay['versions'] = $versions;
        return $previousOverlay;
    }

    // Before its first promotion a Space has no production pointer, yet its
    // version and branch hosts already serve and need the same issuer, keys
    // and Grants. The Space-level config carries them until a pointer exists;
    // after that the pointer's own config is the one access answer.
    $config = is_array($production) && is_array($production['config'] ?? null)
        ? $production['config']
        : _stattic_runtime_stored_space_config($spaceRoot);
    // The route config and the live VERSION's compiled serving config are two
    // different documents, and reading a version-owned key off the route
    // pointer silently yields null forever. Anything finalize resolved (page
    // templates) comes from the version's own metadata.json; anything the
    // control plane may change without a republish (access, the SDK section)
    // comes from the route config above.
    $liveVersionId = $versions['production'] ?? null;
    $liveMetadata = is_string($liveVersionId)
        ? _stattic_runtime_read_json_strict(_stattic_version_root($privateRoot, $spaceId, $liveVersionId) . '/metadata.json')
        : null;
    $liveServingConfig = is_array($liveMetadata) && is_array($liveMetadata['servingConfig'] ?? null)
        ? $liveMetadata['servingConfig']
        : [];
    $authorization = is_array($config['authorization'] ?? null) ? $config['authorization'] : null;
    $grantIndex = is_array($authorization['grantIndex'] ?? null) ? $authorization['grantIndex'] : null;
    $fence = is_string($authorization['fence'] ?? null) ? $authorization['fence'] : 'none';

    // Deliberately narrow (D34): `open` decides whether the serve path may skip
    // loading access code AT ALL, so it is true only when there is provably
    // nothing to enforce. A Space with grants takes the enforcement lane, which
    // may still admit anonymously and keep its shared-cache policy.
    //
    // It is NEVER derived from how many grants the projection carries. "Zero
    // grants" is the *most* protected projection there is, admitting nobody.
    // The authority is the control plane's own public-exposure descriptor
    // (packages/common runtimePublicExposureDescriptorSchema, v>=1, `public`);
    // absent or malformed means not public, which is the fail-closed answer.
    $open = _stattic_runtime_overlay_open($config, $authorization, $grantIndex, $fence, $versions);
    // Whether the owner's access rules let anyone read it, whatever fence
    // holds it now: a platform fence is a hold, not an access change, so
    // setting or lifting one never starts the clear below. The same rule as
    // the control plane's exposure descriptor (runtime/public-exposure.ts),
    // without its fence term.
    $publicNow = _stattic_runtime_access_rules_public($grantIndex);
    // When the Space stopped being public: a browser that read it before keeps
    // its public copies (HTTP cache, storage, a service worker) until told.
    // For a while after, the gate tells it (`Clear-Site-Data`, access-rules.php).
    $privateSince = null;
    if (!$publicNow) {
        $wasPublic = is_array($previousOverlay) && ($previousOverlay['public'] ?? null) === true;
        $privateSince = $wasPublic
            ? time()
            : (is_array($previousOverlay) && is_int($previousOverlay['private_since'] ?? null)
                ? $previousOverlay['private_since']
                : null);
    }
    return [
        'public' => $publicNow,
        'private_since' => $privateSince,
        'users' => $config['users'] ?? null,
        'usersProviderConfig' => $config['usersProviderConfig'] ?? null,
        'open' => $open,
        'fence' => $fence === 'none' ? null : $fence,
        // A tuple, never summed (D30).
        'ownership_revision' => $config['ownership_revision'] ?? null,
        'zero_generation' => in_array($config['zero_generation'] ?? null, ['none', 'legacy_0_8', 'v2', 'spacepress', 'sp_v1'], true) ? $config['zero_generation'] : 'none',
        'zero_generation_set_at' => $config['zero_generation_set_at'] ?? null,
        'legacy_prefix' => ($config['legacy_prefix'] ?? false) === true,
        'live_hostname' => _stattic_runtime_affected_intent_hostnames($privateRoot, $spaceId, 'production')[0] ?? null,
        'access_gen' => is_int($authorization['generation'] ?? null) ? $authorization['generation'] : 0,
        'session_ver' => is_int($authorization['sessionVersion'] ?? null) ? $authorization['sessionVersion'] : 0,
        'versions' => $versions,
        'grants' => $grantIndex,
        // Copied through so the serve path can rebuild the projection without
        // loading access-rules.php to learn the marker.
        'compiled_version' => $authorization['compiledVersion'] ?? null,
        'space_claimed' => ($authorization['spaceClaimed'] ?? null) === true,
        // Required, not presentation trivia: a Space without an `exchange`
        // holds no sfv2_/sfa1_ session (access-rules.php
        // _stattic_access_session_hmac_key), so without it a protected Space is
        // permanently deny-only. Carried verbatim; access-rules.php re-validates
        // every URL in it against the platform destination allowlist.
        'access_page' => is_array($authorization['accessPage'] ?? null)
            ? $authorization['accessPage']
            : null,
        // The box's own visitor-session key (space-identity.php
        // `_stattic_space_session_key`). The overlay is a private-root artifact
        // like the key file, so the key stays on this box; carrying it here
        // keeps the hot path at one HMAC and no extra file read.
        'session_key' => _stattic_space_session_key($privateRoot, $spaceId),
        'exchange' => [
            'acquire_url' => is_string($authorization['acquireUrl'] ?? null) ? $authorization['acquireUrl'] : null,
            'issuer' => is_string($config['visitor_issuer'] ?? null) ? $config['visitor_issuer'] : null,
            'jwks' => is_array($config['visitor_jwks'] ?? null) ? $config['visitor_jwks'] : null,
        ],
        'anonymous_expires_at' => is_string($config['anonymous_expires_at'] ?? null) ? $config['anonymous_expires_at'] : null,
        // The live version's compiled page pointers, so a publisher's own access
        // and 404 templates resolve. `pages.routes[<route>].pages[<id>]` names
        // an artifact under `<version>/pages/`, so it is read from the metadata
        // of the version `production` points at, never from the route config,
        // which has no such key.
        'pages' => is_array($liveServingConfig['pages'] ?? null) ? $liveServingConfig['pages'] : null,
        'content_types' => is_array($config['content_types'] ?? null) ? $config['content_types'] : null,
        // ONE SDK section: Cast endpoints, the Comments configuration the SDK
        // lane answers out of this overlay instead of calling the control
        // plane per request, and the production tag bytes. A large body is
        // moved into the CAS.
        'sdk' => _stattic_runtime_overlay_sdk_section($privateRoot, $spaceId, $config['sdk'] ?? null),
        'billing' => is_array($config['billing'] ?? null) ? $config['billing'] : [],
        'email' => is_array($config['email'] ?? null) ? $config['email'] : null,
        'admission' => is_array($config['admission'] ?? null) ? $config['admission'] : [],
        'brand' => is_array($config['brand'] ?? null) ? $config['brand'] : null,
        // Read at serve time so a `planGated` proxy rule follows the current
        // plan, not what publish baked.
        'entitlements' => $productionHeld
            ? ($previousOverlay['entitlements'] ?? ['externalProxy' => false])
            : _stattic_runtime_stored_entitlements($privateRoot, $spaceId),
    ];
}

// The §4 swap protocol: write the content-addressed overlay -> include it back
// as a self-check -> swap space.json (tmp + rename; the next request's fresh
// pointer read is the visibility protocol).
// An overlay whose content is unchanged keeps its name, and the pointer is left
// alone so `gen` only moves when something actually changed.
function _stattic_runtime_write_space_overlay(string $privateRoot, string $spaceId, array $overlay, ?callable $beforePublish = null): void
{
    $spaceRoot = _stattic_space_root($privateRoot, $spaceId);
    $pointerPath = $spaceRoot . '/space.json';
    $current = _stattic_runtime_read_json_strict($pointerPath);
    $current = is_array($current) ? $current : null;

    $overlay = ['schema' => STATTIC_RUNTIME_ARTIFACT_SCHEMA] + $overlay;
    if (!is_bool($overlay['open'])) {
        _stattic_runtime_route_index_validation_failed('overlay');
    }
    $name = 'overlays/' . _sf_php_artifact_write(
        $spaceRoot . '/overlays',
        'overlay',
        _sf_php_artifact_source($overlay)
    );
    if (($current['overlay'] ?? null) === $name) {
        return;
    }

    // Self-check before the pointer names it: a torn or unparsable overlay is a
    // site-wide denial (D28), so it must never become reachable.
    $loaded = include $spaceRoot . '/' . $name;
    if (!is_array($loaded) || !is_bool($loaded['open'] ?? null) || ($loaded['schema'] ?? null) !== STATTIC_RUNTIME_ARTIFACT_SCHEMA) {
        _stattic_runtime_route_index_validation_failed('overlay');
    }

    if ($beforePublish !== null) {
        $previousName = $current['overlay'] ?? null;
        $previousOverlay = is_string($previousName) && is_file($spaceRoot . '/' . $previousName)
            ? include $spaceRoot . '/' . $previousName : null;
        $servingOverlay = $overlay;
        unset($servingOverlay['schema']);
        if (is_array($previousOverlay)) {
            unset($previousOverlay['schema']);
        }
        if (!_stattic_runtime_projection_equal($previousOverlay, $servingOverlay)) {
            $beforePublish(_stattic_runtime_overlay_hostnames($privateRoot, $spaceId));
        }
    }
    _sf_json_write($pointerPath, [
        'schema' => STATTIC_RUNTIME_ARTIFACT_SCHEMA,
        'gen' => is_int($current['gen'] ?? null) ? $current['gen'] + 1 : 1,
        'overlay' => $name,
    ]);
}

function _stattic_runtime_route_entries_valid(array $hostnames, array $hostRoutes): bool
{
    foreach ($hostnames as $hostname => $entry) {
        if (!is_string($hostname) || !is_array($entry) || !_stattic_runtime_optional_id_valid($entry['space_id'] ?? null)) {
            return false;
        }
        if (array_key_exists('route_action', $entry)) {
            if (!_stattic_runtime_route_action_valid($entry['route_action'], true)) {
                return false;
            }
            continue;
        }
        if (
            ($entry['version_id'] ?? null) !== null && !_stattic_runtime_optional_id_valid($entry['version_id'])
        ) {
            return false;
        }
    }
    return array_all($hostRoutes, static fn (mixed $routes, mixed $hostname): bool =>
        is_string($hostname)
        && is_array($routes)
        && array_all($routes, static fn (mixed $route): bool =>
            is_array($route) && _stattic_runtime_route_entry_valid($route)));
}

function _stattic_runtime_route_entry_valid(array $route): bool
{
    return _stattic_runtime_route_action_valid($route['route_action'] ?? null, false)
        && is_string($route['location'] ?? null)
        && $route['location'] !== ''
        && $route['location'][0] === '/';
}

function _stattic_runtime_route_action_valid(mixed $action, bool $allowTombstone): bool
{
    if (!is_array($action) || !is_string($action['action'] ?? null)) {
        return false;
    }
    if ($action['action'] === 'serve') {
        return _stattic_runtime_optional_id_valid($action['version_id'] ?? null)
            && _stattic_runtime_optional_id_valid($action['space_id'] ?? null)
            && is_string($action['target_prefix'] ?? null)
            && $action['target_prefix'] !== ''
            && $action['target_prefix'][0] === '/';
    }
    if ($action['action'] === 'redirect') {
        $status = (int) ($action['status'] ?? 0);
        return is_string($action['destination'] ?? null)
            && $action['destination'] !== ''
            && _stattic_runtime_redirect_target_safe($action['destination'], 'redirect')
            && in_array($status, [301, 302, 303, 307, 308], true)
            && is_string($action['cache_control'] ?? null)
            && $action['cache_control'] !== ''
            && ($action['methods'] ?? null) === STATTIC_VISITOR_METHODS;
    }
    if ($action['action'] === 'proxy') {
        return _stattic_runtime_proxy_route_policy_valid($action);
    }
    if ($action['action'] === 'robots_txt') {
        return ($action['body'] ?? null) === STATTIC_NOINDEX_ROBOTS_BODY
            && ($action['content_type'] ?? null) === 'text/plain; charset=utf-8'
            && is_string($action['cache_control'] ?? null)
            && $action['cache_control'] !== ''
            && ($action['methods'] ?? null) === ['GET', 'HEAD'];
    }
    if ($action['action'] === 'tombstone') {
        return $allowTombstone && _stattic_runtime_tombstone_route_action_valid($action);
    }
    if ($action['action'] === 'platform_error') {
        return ($action['page_id'] ?? null) === 'version-pending'
            && (int) ($action['status'] ?? 0) === 503
            && is_string($action['cache_control'] ?? null)
            && $action['cache_control'] !== ''
            && is_string($action['message'] ?? null)
            && $action['message'] !== ''
            && ($action['methods'] ?? null) === STATTIC_VISITOR_METHODS;
    }
    return false;
}

function _stattic_runtime_optional_id_valid(mixed $value): bool
{
    return is_string($value) && preg_match('/^[A-Za-z0-9._-]{1,128}$/', $value) === 1 && !str_contains($value, '..');
}

function _stattic_runtime_proxy_route_policy_valid(array $action): bool
{
    // Serve-time shape contract (shared/egress.php) plus a compile-time-only
    // egress check on the upstream host.
    return _stattic_egress_proxy_policy_shape_valid($action)
        && _stattic_runtime_proxy_upstream_public((string) $action['upstream']);
}

function _stattic_runtime_proxy_upstream_public(string $upstream): bool
{
    $parts = parse_url($upstream);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = (string) ($parts['host'] ?? '');
    $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    // _stattic_egress_host_allowed is only a compile-time syntactic gate: it
    // rejects internal/loopback names and non-public IP literals but cannot
    // resolve a DNS name, so a hostname pointing at a private address passes
    // here. That is intentional. The authoritative SSRF gate is the
    // request-time resolution in runtime/proxy.php
    // (_stattic_egress_resolve_public_ips), which re-checks every resolved IP
    // and pins curl to it.
    return in_array($scheme, ['http', 'https'], true)
        && $host !== ''
        && _stattic_egress_host_allowed($host, $port, STATTIC_EGRESS_SCOPE_OPEN)
        && !isset($parts['user'])
        && !isset($parts['pass']);
}

function _stattic_runtime_route_index_validation_failed(string $artifact): never
{
    _stattic_problem_response(
        422,
        'runtime_route_index_validation_failed',
        'Runtime route index validation failed.',
        ['details' => ['artifact' => $artifact]],
    );
}

function _stattic_runtime_redirect_target_safe(string $destination, string $action, ?array &$failureDetails = null): bool
{
    $parts = parse_url($destination);
    $path = is_array($parts) ? (string) ($parts['path'] ?? '') : $destination;
    if ($path === '') {
        $safe = $action === 'redirect';
        if (!$safe) {
            $failureDetails = ['path' => $path, 'reason' => 'empty_non_redirect_target'];
        }
        return $safe;
    }

    if ($action === 'proxy') {
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            $failureDetails = ['path' => $path, 'reason' => 'invalid_proxy_url'];
            return false;
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        // Compile-time syntactic gate only (internal names + non-public IP
        // literals). It never resolves DNS, so a private-pointing hostname
        // passes; the authoritative SSRF enforcement is request-time in
        // runtime/proxy.php (_stattic_egress_resolve_public_ips). Not a
        // complete safety check on its own.
        if (!_stattic_egress_host_allowed($host, $port, STATTIC_EGRESS_SCOPE_OPEN)) {
            $failureDetails = ['path' => $path, 'host' => $host, 'reason' => 'proxy_host_not_allowed'];
            return false;
        }
    }

    if (!str_starts_with($path, '/')) {
        $safe = $action === 'redirect';
        if (!$safe) {
            $failureDetails = ['path' => $path, 'reason' => 'relative_non_redirect_target'];
        }
        return $safe;
    }
    if ($path === '/') {
        return true;
    }

    $validationPath = rtrim(ltrim($path, '/'), '/');
    if ($validationPath === '') {
        return true;
    }

    // A namespace whose control row admits destinations (`/__first`) is
    // reserved against tenant files only. Judge such a destination with its
    // root segment swapped for an ordinary name of the same length, so every
    // other file rule (length, `.htaccess`, nested `__spacefast`, malformed
    // segments) still answers exactly as it would anywhere else.
    $rootLength = strcspn($validationPath, '/');
    $policyPath = _stattic_control_path_is_destination($path)
        ? str_repeat('a', $rootLength) . substr($validationPath, $rootLength)
        : $validationPath;
    $violation = _stattic_static_upload_path_violation($policyPath);
    if (is_array($violation)) {
        $failureDetails = [
            'path' => $path,
            'validation_path' => $validationPath,
            'reason' => (string) ($violation['code'] ?? 'static_upload_path_violation'),
        ];
        return false;
    }

    return true;
}

/**
 * Finalize must complete D1 migrations before any route pointer can activate.
 * A preview (`$previewVersionId`) migrates its own scope, never live tables.
 */
function _stattic_runtime_apply_d1_migrations(array $functions, string $privateRoot, string $spaceId, ?string $previewVersionId = null, bool $allowApplied = false): void
{
    $databases = $functions['artifact']['d1'] ?? [];
    if ($databases === []) return;
    require_once __DIR__ . '/../shared/d1-broker.php';
    _stattic_db_broker_bind_provider();
    try {
        _sf_d1_migrate($spaceId, $databases, $previewVersionId, $allowApplied);
        if ($previewVersionId !== null) {
            require_once __DIR__ . '/../shared/preview.php';
            _stattic_preview_d1_mark_ready($privateRoot, $spaceId, $previewVersionId);
        }
    } catch (Throwable $error) {
        $message = $error->getMessage();
        if (!str_starts_with($message, 'D1_')) $message = 'D1 database migrations failed.';
        _stattic_problem_response(422, 'd1_migration_failed', $message);
    } finally {
        _stattic_db_broker_close();
    }
}
