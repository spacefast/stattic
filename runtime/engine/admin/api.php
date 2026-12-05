<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/context.php';
require_once __DIR__ . '/../shared/storage.php';
require_once __DIR__ . '/auth.php';

// Bootstrap for both direct admin entrypoints (entrypoints/management.php,
// entrypoints/upload.php): identity, the undeployed 503, then the surface's
// route table.
function _stattic_runtime_admin_entrypoint(string $engineRoot, string $surface): void
{
    $storageRoot = _stattic_runtime_install_root($engineRoot) . '/storage';
    // Bind the lazy private root before any auth: the JWT verifier resolves
    // SPACEFAST_RUNTIME_INSTANCE_ID through _stattic_config_value, which reads
    // `<privateRoot>/config.php` only through this global. Without the bind the
    // admin lanes see an empty instance id and refuse every management token
    // as runtime_instance_mismatch on a box whose identity lives in the config
    // file rather than provider persist_data.
    _stattic_access_private_root($storageRoot);
    _stattic_emit_runtime_identity();
    if (!is_dir($storageRoot)) {
        _stattic_problem_response(503, 'runtime_undeployed', 'Runtime storage is not provisioned on this site.');
    }
    [$requestMethod, $requestPath] = _stattic_runtime_entrypoint_request();
    _stattic_runtime_admin_api($storageRoot, $requestMethod, $requestPath, $surface);
}

// Auth lanes are hard security boundaries: each lane's verifier pins its own
// `aud` before trusting a claim, so one lane's token cannot authorize another's
// row.
function _stattic_runtime_admin_api(string $privateRoot, string $method, string $requestPath, string $surface): void
{
    _stattic_runtime_admin_register_error_envelope();
    // CORS headers and the preflight answer come BEFORE route resolution. A 404
    // without these headers reaches the browser as an opaque CORS failure that
    // names the wrong problem, and a preflight that 404s blocks the real request
    // outright. A preflight carries no credentials; the real request is still
    // resolved and authorized below.
    _stattic_runtime_cors_headers();
    if ($method === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    [$resolveRoutePath, $routeNotFound] = $surface === 'upload'
        ? [_stattic_runtime_upload_api_route_path(...), _stattic_runtime_upload_route_not_found(...)]
        : [_stattic_runtime_management_api_route_path(...), _stattic_runtime_route_not_found(...)];

    $routePath = $resolveRoutePath($requestPath);
    if (!is_string($routePath)) {
        $routeNotFound();
    }

    foreach (_stattic_runtime_admin_routes($surface) as $route) {
        if (preg_match($route['pattern'], $routePath, $matches) !== 1) {
            continue;
        }
        if (!in_array($method, $route['methods'], true)) {
            $mismatch = $route['method_mismatch'];
            if ($mismatch === null) {
                continue;
            }
            _stattic_method_not_allowed($mismatch['allow'], [
                'code' => $mismatch['code'],
                'message' => $mismatch['message'],
            ]);
        }
        // SSH dispatch normally carries JSON. The bounded version-file reader
        // has its own base64 envelope so provider edge interception cannot make
        // already accepted source or served bytes unreadable. Other streaming
        // routes stay HTTP-only.
        if (
            $route['binary']
            && defined('STATTIC_RUNTIME_DISPATCH_CLI')
            && $route['action'] !== 'read_version_source'
        ) {
            _stattic_problem_response(400, 'runtime_dispatch_unsupported_path', 'Binary endpoints are not dispatchable over this transport.');
        }
        _stattic_runtime_admin_run_route($privateRoot, $route, $matches);
    }

    $routeNotFound();
}

// Error envelope for the admin API. Armed before JWT verification, so an
// unauthenticated caller reaches these handlers: they answer a fixed 500
// carrying only a correlation id and send the real Throwable or fatal text
// (paths, include chains) to error_log alone. The id is minted once per request
// and shared by both handlers, so an operator can match the caller's response
// to the logged cause.
function _stattic_runtime_admin_register_error_envelope(): void
{
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;

    $correlationId = bin2hex(random_bytes(8));

    set_exception_handler(static function (Throwable $error) use ($correlationId): void {
        error_log(sprintf(
            'spacefast admin api uncaught %s [%s]%s: %s',
            get_debug_type($error),
            $correlationId,
            _stattic_runtime_management_log_suffix(),
            $error->getMessage()
        ));
        if ($error instanceof StatticRuntimePrivateStorageUnavailable) {
            _stattic_problem_response(503, 'private_storage_unavailable', 'Runtime storage is unavailable. Retry shortly.');
        }
        _stattic_problem_response(
            500,
            'runtime_internal_error',
            'The runtime API hit an unexpected error.',
            ['details' => ['correlation_id' => $correlationId]]
        );
    });

    register_shutdown_function(static function () use ($correlationId): void {
        $error = error_get_last();
        if (!is_array($error)) {
            return;
        }
        $type = is_int($error['type'] ?? null) ? $error['type'] : 0;
        if (!in_array($type, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        if (!defined('STATTIC_RUNTIME_DISPATCH_CLI') && headers_sent()) {
            return;
        }
        error_log(sprintf(
            'spacefast admin api fatal type=%d [%s]%s: %s',
            $type,
            $correlationId,
            _stattic_runtime_management_log_suffix(),
            isset($error['message']) && is_string($error['message']) ? $error['message'] : ''
        ));
        _stattic_problem_response(
            500,
            'runtime_fatal_error',
            'The runtime API hit a fatal error.',
            ['details' => ['correlation_id' => $correlationId]]
        );
    });
}

// Handlers respond and exit; a handler that RETURNS falls back into the dispatch
// loop and keeps matching later rows.
function _stattic_runtime_admin_run_route(string $privateRoot, array $route, array $matches): void
{
    $handler = $route['handler'];

    if ($route['lane'] === 'management') {
        require_once __DIR__ . '/management.php';
        // A route-index rebuild on a many-space site can exceed the default PHP
        // execution budget, and a mid-rebuild kill leaves work half done behind
        // a 504. These requests are JWT-authed, low-volume, and off the public
        // hot path.
        set_time_limit(0);
        $required = [];
        foreach ($route['scope'] as $field => $captureIndex) {
            $required[$field] = _stattic_runtime_id($matches[$captureIndex], $field);
        }
        $action = $route['action'];
        // This capability has its own signed mutation scope. An older engine
        // expects the original action and refuses before touching serving state.
        if (($_SERVER['HTTP_X_SPACEFAST_RUNTIME_CAPABILITY'] ?? '') === 'runtime.spacepress.unclaimed.v1'
            && in_array($action, ['finalize_version', 'initialize_spacepress_version', 'update_route', 'update_hostname_intent', 'update_space_config'], true)) {
            $action = 'unclaimed_spacepress_' . $action;
        }
        $claims = _stattic_runtime_require_management_jwt($privateRoot, $action, $required);
        // A heartbeat arms the stale-box cutoff for its lease; a write from a
        // control plane that runs no heartbeat sweep disarms it
        // (shared/box-sync.php).
        require_once __DIR__ . '/../shared/box-sync.php';
        _stattic_box_sync_observe($privateRoot, $route['action'], $route['methods'][0], $claims);
        // Handlers trust this scope validation and never re-run it: they receive
        // the validated (trimmed) ids positionally.
        $args = [$privateRoot, ...array_values($required), $claims];
        $spaceLockId = null;
        if ($route['lock'] === 'space') {
            // An unresolvable scope falls back to the site lock: correctness
            // over concurrency.
            $spaceLockId = isset($required['space_id']) && is_string($required['space_id']) && $required['space_id'] !== ''
                ? $required['space_id']
                : null;
        }
        $run = static fn () => $handler(...$args);
        if ($spaceLockId !== null) {
            _stattic_runtime_with_space_write_lock($privateRoot, $spaceLockId, $run);
        } elseif ($route['lock'] !== 'none') {
            _stattic_runtime_with_write_lock($privateRoot, $run);
        } else {
            $run();
        }
        return;
    }

    require_once __DIR__ . '/upload.php';
    _stattic_runtime_reject_s3_control_operation($route['methods'][0]);
    $claims = _stattic_runtime_require_upload_jwt($privateRoot);
    $args = [$privateRoot, ...array_slice($matches, 1, $route['captures']), $claims];
    $handler(...$args);
}

// Row fields: lane, methods, pattern, binary (streams bytes or writes a raw
// response; never dispatchable over the SSH envelope transport),
// method_mismatch (null = keep scanning, otherwise the 405 answered when the
// pattern matches but the method does not), plus the lane-specific auth inputs.
function _stattic_runtime_admin_routes(string $surface): array
{
    if ($surface === 'upload') {
        return _stattic_runtime_admin_upload_routes();
    }
    return _stattic_runtime_admin_management_routes();
}

// Management lane rows: [method, pattern, action, scope (claim key => capture
// index, ascending), lock, binary, handler]. Handlers are called as
// ($privateRoot, ...$scopeIds, $claims); one that omits the trailing parameter
// still receives it positionally, so never widen such a signature without
// declaring the `array $claims` it would silently pick up.
//
// A route earns lock='space' ONLY when every write it makes transitively stays
// in that one space's storage. delete_space MUST share finalize_version's
// per-space lock: a publish writing into the space tree while the delete
// unlinks it recreates a deleted Space.
function _stattic_runtime_admin_management_routes(): array
{
    $rows = [
        ['GET', '#^/state$#', 'read_state', [], 'none', false, '_stattic_runtime_state_route'],
        // The control plane's signed proof that it can still reach this box.
        ['POST', '#^/heartbeat$#', 'box_heartbeat', [], 'none', false, '_stattic_runtime_heartbeat_route'],
        ['POST', '#^/events/drain$#', 'drain_events', [], 'none', false, '_stattic_runtime_drain_callback_events'],
        ['POST', '#^/events/ack$#', 'ack_events', [], 'none', false, '_stattic_runtime_ack_callback_events'],
        ['POST', '#^/application-journal/drain$#', 'drain_application_journal', [], 'none', false, '_stattic_runtime_application_journal_drain'],
        ['POST', '#^/application-journal/complete$#', 'complete_application_journal', [], 'none', false, '_stattic_runtime_application_journal_complete'],
        ['POST', '#^/jobs$#', 'create_engine_job', [], 'none', false, '_stattic_runtime_jobs_create_route'],
        ['POST', '#^/jobs/tick$#', 'tick_engine_jobs', [], 'none', false, '_stattic_runtime_jobs_tick_route'],
        ['GET', '#^/jobs/([^/]+)$#', 'get_engine_job', ['job_id' => 1], 'none', false, '_stattic_runtime_jobs_get_route'],
        ['POST', '#^/engine/update$#', 'update_engine', [], 'none', false, '_stattic_engine_update_route'],
        ['GET', '#^/spaces/([^/]+)/versions/([^/]+)/zero/db/dump$#', 'zero_db_dump', ['space_id' => 1, 'version_id' => 2], 'none', false, '_stattic_zero_db_dump'],
        ['GET', '#^/spaces/([^/]+)/versions/([^/]+)/zero/db/export$#', 'zero_db_export', ['space_id' => 1, 'version_id' => 2], 'none', false, '_stattic_zero_db_export'],
        // Space data (admin/space-db.php). Writes take no lock: each call is one
        // MySQL transaction and touches nothing in the space's storage tree.
        ['GET', '#^/spaces/([^/]+)/db/tables$#', 'space_db_tables', ['space_id' => 1], 'none', false, '_stattic_space_db_tables_route'],
        ['POST', '#^/spaces/([^/]+)/db/rows/query$#', 'space_db_rows_query', ['space_id' => 1], 'none', false, '_stattic_space_db_rows_query_route'],
        ['POST', '#^/spaces/([^/]+)/db/rows/insert$#', 'space_db_rows_insert', ['space_id' => 1], 'none', false, '_stattic_space_db_rows_insert_route'],
        ['POST', '#^/spaces/([^/]+)/db/rows/update$#', 'space_db_rows_update', ['space_id' => 1], 'none', false, '_stattic_space_db_rows_update_route'],
        ['POST', '#^/spaces/([^/]+)/db/rows/delete$#', 'space_db_rows_delete', ['space_id' => 1], 'none', false, '_stattic_space_db_rows_delete_route'],
        ['GET', '#^/spaces/([^/]+)/storage$#', 'storage_list', ['space_id' => 1], 'none', false, '_stattic_storage_list'],
        ['POST', '#^/spaces/([^/]+)/storage$#', 'storage_upload', ['space_id' => 1], 'space', true, '_stattic_storage_object_create'],
        ['POST', '#^/spaces/([^/]+)/storage/private$#', 'storage_upload_private', ['space_id' => 1], 'space', true, '_stattic_storage_object_create'],
        ['POST', '#^/spaces/([^/]+)/storage/commerce$#', 'storage_upload_commerce', ['space_id' => 1], 'space', true, '_stattic_storage_object_create'],
        ['GET', '#^/spaces/([^/]+)/storage/commerce-retention$#', 'storage_commerce_retention', ['space_id' => 1], 'space', false, '_stattic_storage_commerce_retention_state'],
        ['POST', '#^/spaces/([^/]+)/storage/commerce/([a-f0-9]{32})/retain$#', 'storage_retain_commerce', ['space_id' => 1, 'storage_object_id' => 2], 'space', false, '_stattic_storage_retain_commerce'],
        ['GET', '#^/spaces/([^/]+)/storage/commerce/([a-f0-9]{32})$#', 'storage_read_commerce', ['space_id' => 1, 'storage_object_id' => 2], 'none', false, '_stattic_storage_object_read'],
        ['HEAD', '#^/spaces/([^/]+)/storage/commerce/([a-f0-9]{32})$#', 'storage_read_commerce', ['space_id' => 1, 'storage_object_id' => 2], 'none', false, '_stattic_storage_object_read'],
        ['GET', '#^/spaces/([^/]+)/storage/([a-f0-9]{32})$#', 'storage_read', ['space_id' => 1, 'storage_object_id' => 2], 'none', false, '_stattic_storage_object_read'],
        ['DELETE', '#^/spaces/([^/]+)/storage/([a-f0-9]{32})$#', 'storage_delete', ['space_id' => 1, 'storage_object_id' => 2], 'space', false, '_stattic_storage_object_delete'],
        ['GET', '#^/spaces/([^/]+)/storage/read-key$#', 'storage_read_key', ['space_id' => 1], 'none', false, '_stattic_storage_read_key_get'],
        ['POST', '#^/storage/read-key/rotate$#', 'rotate_storage_read_key', [], 'site', false, '_stattic_storage_read_key_rotate'],
        ['PUT', '#^/spaces/([^/]+)/build-sources/([^/]+)$#', 'build_source_put', ['space_id' => 1, 'build_id' => 2], 'space', true, '_stattic_build_source_put'],
        ['POST', '#^/spaces/([^/]+)/static-zip$#', 'ingest_static_zip', ['space_id' => 1], 'space', true, '_stattic_runtime_static_zip_ingest'],
        ['PUT', '#^/spaces/([^/]+)/generated-blobs$#', 'put_generated_blob', ['space_id' => 1], 'space', true, '_stattic_runtime_generated_blob_put'],
        ['GET', '#^/spaces/([^/]+)/build-sources/([^/]+)$#', 'build_source_get', ['space_id' => 1, 'build_id' => 2], 'none', false, '_stattic_build_source_get'],
        ['GET', '#^/spaces/([^/]+)/build-sources/([^/]+)/body$#', 'build_source_read', ['space_id' => 1, 'build_id' => 2], 'none', true, '_stattic_build_source_read'],
        ['DELETE', '#^/spaces/([^/]+)/build-sources/([^/]+)$#', 'build_source_delete', ['space_id' => 1, 'build_id' => 2], 'space', false, '_stattic_build_source_delete'],
        ['POST', '#^/spaces/([^/]+)/versions$#', 'create_version', ['space_id' => 1], 'space', false, '_stattic_runtime_create_version'],
        ['GET', '#^/spaces/([^/]+)/versions/([^/]+)/uploads$#', 'get_upload_session', ['space_id' => 1, 'version_id' => 2], 'none', false, '_stattic_runtime_get_upload_session'],
        ['GET', '#^/spaces/([^/]+)/versions/([^/]+)/source$#', 'read_version_source', ['space_id' => 1, 'version_id' => 2], 'none', true, '_stattic_runtime_read_version_source_route'],
        ['GET', '#^/spaces/([^/]+)/versions/([^/]+)/investigation-code-artifact$#', 'read_version_investigation_code_artifact', ['space_id' => 1, 'version_id' => 2], 'none', true, '_stattic_runtime_read_version_investigation_code_artifact_route'],
        ['GET', '#^/spaces/([^/]+)/versions/([^/]+)/execution-artifacts$#', 'list_version_execution_artifacts', ['space_id' => 1, 'version_id' => 2], 'none', false, '_stattic_runtime_list_execution_artifacts_route'],
        ['GET', '#^/spaces/([^/]+)/versions/([^/]+)/evidence/files$#', 'list_version_evidence', ['space_id' => 1, 'version_id' => 2], 'none', false, '_stattic_runtime_list_version_evidence_route'],
        ['GET', '#^/spaces/([^/]+)/versions/([^/]+)/evidence/source$#', 'read_version_evidence', ['space_id' => 1, 'version_id' => 2], 'none', true, '_stattic_runtime_read_version_evidence_route'],
        ['GET', '#^/spaces/([^/]+)/versions/([^/]+)/files$#', 'list_version_files', ['space_id' => 1, 'version_id' => 2], 'none', false, '_stattic_runtime_list_version_files_route'],
        ['POST', '#^/spaces/([^/]+)/purge$#', 'purge_space', ['space_id' => 1], 'none', false, '_stattic_runtime_purge_space_route'],
        ['POST', '#^/spaces/([^/]+)/purge/settle$#', 'settle_space_purge', ['space_id' => 1], 'none', false, '_stattic_runtime_settle_space_purge_route'],
        ['POST', '#^/spaces/([^/]+)/versions/([^/]+)/finalize$#', 'finalize_version', ['space_id' => 1, 'version_id' => 2], 'space', false, '_stattic_runtime_finalize_version'],
        ['POST', '#^/spaces/([^/]+)/versions/([^/]+)/spacepress/initialize$#', 'initialize_spacepress_version', ['space_id' => 1, 'version_id' => 2], 'space', false, '_stattic_runtime_spacepress_initialize_route'],
        ['POST', '#^/spaces/([^/]+)/versions/([^/]+)/spacepress/initialize/v2$#', 'initialize_spacepress_version', ['space_id' => 1, 'version_id' => 2], 'space', false, '_stattic_runtime_spacepress_initialize_v2_route'],
        ['POST', '#^/spaces/([^/]+)/versions/([^/]+)/zero/migrate$#', 'apply_zero_migrations', ['space_id' => 1, 'version_id' => 2], 'space', false, '_stattic_runtime_apply_version_zero_migrations'],
        ['DELETE', '#^/spaces/([^/]+)/routes/([^/]+)$#', 'delete_route', ['space_id' => 1, 'route_name' => 2], 'space', false, '_stattic_runtime_delete_route'],
        ['PUT', '#^/spaces/([^/]+)/routes/([^/]+)$#', 'update_route', ['space_id' => 1, 'route_name' => 2], 'space', false, '_stattic_runtime_put_route'],
        ['PUT', '#^/spaces/([^/]+)/hostname-intent$#', 'update_hostname_intent', ['space_id' => 1], 'space', false, '_stattic_runtime_put_hostname_intent'],
        ['PUT', '#^/spaces/([^/]+)/config$#', 'update_space_config', ['space_id' => 1], 'space', false, '_stattic_runtime_put_space_config'],
        ['PUT', '#^/spaces/([^/]+)/site-metadata$#', 'update_space_site_metadata', ['space_id' => 1], 'space', false, '_stattic_runtime_put_space_site_metadata'],
        ['GET', '#^/spaces/([^/]+)/identity$#', 'read_space_identity', ['space_id' => 1], 'none', false, '_stattic_runtime_space_identity_route'],
        ['PUT', '#^/spaces/([^/]+)/tombstones$#', 'update_tombstones', ['space_id' => 1], 'space', false, '_stattic_runtime_put_tombstones'],
        ['POST', '#^/spaces/([^/]+)/delete$#', 'delete_space', ['space_id' => 1], 'space', false, '_stattic_runtime_delete_space'],
        ['POST', '#^/spaces/([^/]+)/cleanup$#', 'cleanup_space_garbage', ['space_id' => 1], 'none', false, '_stattic_runtime_cleanup_space_garbage'],
        ['POST', '#^/spaces/([^/]+)/repair$#', 'repair_space', ['space_id' => 1], 'site', false, '_stattic_runtime_repair_space'],
    ];

    $routes = [];
    foreach ($rows as [$routeMethod, $pattern, $action, $scope, $lock, $binary, $handler]) {
        $routes[] = [
            'lane' => 'management',
            'methods' => [$routeMethod],
            'pattern' => $pattern,
            'binary' => $binary,
            // Management routes never 405: a method mismatch keeps scanning and
            // falls through to the surface 404.
            'method_mismatch' => null,
            'action' => $action,
            'scope' => $scope,
            'lock' => $lock,
            'handler' => $handler,
        ];
    }
    return $routes;
}

// Upload lane rows: [method, pattern, binary (streams bytes or writes a raw
// response), captures (how many pattern groups the handler takes), the 405
// message answered when the pattern matches but the method does not; null keeps
// scanning and falls through to the surface 404]. Handlers are called as
// ($privateRoot, ...$captures, $claims), the same shape the management lane
// uses. The upload JWT resolves the session from its OWN claims, so a capture
// is never the authorization.
function _stattic_runtime_admin_upload_routes(): array
{
    $rows = [
        ['POST', '#^/spaces/([^/]+)/blobs/have$#', false, 1, 'Blob negotiation only supports POST.', '_stattic_runtime_upload_blobs_have'],
        ['PUT', '#^/([^/]+)/blobs$#', true, 1, 'Bulk CAS upload only supports PUT.', '_stattic_runtime_upload_bulk_cas'],
        ['PUT', '#^/([^/]+)/files/(.+)$#', true, 2, 'File upload only supports PUT.', '_stattic_runtime_upload_file'],
        ['PUT', '#^/spaces/([^/]+)/blobs/([^/]+)$#', true, 2, 'Blob upload only supports PUT.', '_stattic_runtime_upload_blob'],
        ['POST', '#^/([^/]+)/fetch/files/(.+)$#', false, 2, null, '_stattic_runtime_upload_file_from_url'],
    ];

    $routes = [];
    foreach ($rows as [$routeMethod, $pattern, $binary, $captures, $mismatch, $handler]) {
        $routes[] = [
            'lane' => 'upload',
            'methods' => [$routeMethod],
            'pattern' => $pattern,
            'binary' => $binary,
            'method_mismatch' => $mismatch === null ? null : [
                'allow' => $routeMethod,
                'code' => 'runtime_upload_operation_not_supported',
                'message' => $mismatch,
            ],
            'captures' => $captures,
            'handler' => $handler,
        ];
    }
    return $routes;
}
