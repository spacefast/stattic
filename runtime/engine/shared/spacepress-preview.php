<?php
declare(strict_types=1);

// SpacePress previews: every version served on a version or branch hostname,
// except the one the production route selects, runs on its own SQLite
// database, seeded from that version's code on its first WordPress request.
// Production keeps the Space's WordPress tables. See
// docs/decisions/2026-11-20-spacepress-previews-use-a-database-per-version.md.
//
// One directory per preview version, next to the immutable version:
//
//   spaces/<space>/previews/<version>/
//     state.json         the preview's phase (spacepress-lifecycle-machine.php):
//                        unseeded, seeding, ready, failed or pruning
//     scope              random token; with the version it names the table
//                        prefix and object-cache scope, new for every seed
//     database.sqlite*   the preview's database (plus -wal, -shm, .lock files)
//     manifest.json      the version's manifest as the seed read it: the build
//                        the preview loads, though promote may compile the
//                        version again and point the version at a newer one
//     ready.json         the ready marker older engines read, written with state.json
//     store/             the version's SpacePress store, with its own ready/
//     prebuilt/          the preview's prebuilt HTML/Markdown cache
//     content-media/     the preview's uploads
//     .preview.lock      shared by every request that serves it, exclusive
//                        for the one request that seeds, repairs or prunes it
//     .seed.lock         the seed lock older engines take, held with it

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/spacepress.php';
require_once __DIR__ . '/preview.php';
require_once __DIR__ . '/spacepress-lifecycle-machine.php';

const STATTIC_SPACEPRESS_PREVIEW_DATABASE = 'database.sqlite';
const STATTIC_SPACEPRESS_PREVIEW_PLUGIN = 'sqlite-database-integration';
const STATTIC_SPACEPRESS_PREVIEW_LOCKS = ['.preview.lock', '.seed.lock'];

function _stattic_spacepress_preview_dir(string $privateRoot, string $spaceId, string $versionId): string
{
    return $privateRoot . '/spaces/' . $spaceId . '/previews/' . $versionId;
}

/** The version's compiled SpacePress root (`.spacepress-compiled`, or `.zero-compiled` before the rename). */
function _stattic_spacepress_preview_compiled(string $privateRoot, string $spaceId, string $versionId): ?string
{
    return _stattic_spacepress_version_root(_stattic_version_root($privateRoot, $spaceId, $versionId));
}

/**
 * Whether this request binds a SpacePress version as a preview: the version is
 * SpacePress and the serving lane (preview.php) says preview. An unreadable
 * live route is no evidence the version is live, so it binds as a preview and
 * never touches the live tables.
 */
function _stattic_spacepress_is_preview(string $privateRoot, string $spaceId, string $versionId, array $serving): bool
{
    if (_stattic_spacepress_preview_compiled($privateRoot, $spaceId, $versionId) === null) return false;
    try {
        return _stattic_spacepress_serving_lane($privateRoot, $spaceId, $versionId, $serving) === 'preview';
    } catch (RuntimeException) {
        return true;
    }
}

/** Whether a SpacePress version finished its finalize, with or without a database. */
function _stattic_spacepress_finalized(string $compiledRoot): bool
{
    return _sf_sp_version_finalized(_stattic_spacepress_version_state($compiledRoot, basename(dirname($compiledRoot))));
}

/** What is on disk for one preview, for `_sf_sp_preview_read_state`. */
function _stattic_spacepress_preview_snapshot(string $dir, string $versionId, ?array $versionManifest): array
{
    clearstatcache();
    $scope = @file_get_contents($dir . '/scope');
    $store = $dir . '/store';
    $pinned = _stattic_spacepress_manifest($dir);
    $readMarker = static function (string $path) use ($versionId): ?array {
        if (!is_file($path)) return null;
        $marker = _stattic_runtime_read_json($path);
        if (!is_array($marker)) return null;
        if (($marker['version_id'] ?? $versionId) !== $versionId) {
            throw new RuntimeException('The SpacePress preview marker belongs to another version.');
        }
        $marker['build'] = _stattic_spacepress_preview_build($marker);
        return $marker;
    };
    $database = $dir . '/' . STATTIC_SPACEPRESS_PREVIEW_DATABASE;
    $pinnedBuild = _stattic_spacepress_preview_build($pinned);
    $receipts = is_file($dir . '/ready.json') ? [] : (glob($store . '/ready/*.json') ?: []);
    $receiptBuild = null;
    if ($pinnedBuild !== null && $receipts === [$store . '/ready/' . $pinnedBuild . '.json'] && !is_link($receipts[0])) {
        $receipt = _stattic_runtime_read_json($receipts[0]);
        $receiptBuild = is_array($receipt) ? _stattic_spacepress_preview_build($receipt) : null;
    }
    return [
        'state' => $readMarker($dir . '/state.json'),
        'ready' => $readMarker($dir . '/ready.json'),
        'ready_marker' => file_exists($dir . '/ready.json') || is_link($dir . '/ready.json'),
        'pinned_build' => $pinnedBuild,
        'pinned_manifest' => $pinned,
        'version_build' => _stattic_spacepress_preview_build($versionManifest),
        'scope' => is_string($scope) && preg_match('/\A[0-9a-f]{32}\z/D', $scope) === 1,
        'database' => is_file($database) && !is_link($database),
        'database_files' => array_filter(
            ['', '-wal', '-shm', '-journal'],
            static fn (string $suffix): bool => file_exists($database . $suffix) || is_link($database . $suffix)
        ) !== [],
        'store_receipt' => $receipts !== [],
        'receipt_build' => $receiptBuild,
        'database_corrupt' => is_string($scope) && is_file($dir . '/database-corrupt')
            && @file_get_contents($dir . '/database-corrupt') === $scope,
        'store' => is_dir($store . '/ready') && is_dir($store . '/runtime') && is_dir($store . '/app') && is_dir($store . '/build'),
    ];
}

/** Whether SQLite itself finds the seeded database sound. */
function _stattic_spacepress_preview_database_sound(string $path): bool
{
    try {
        $database = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $verdict = $database->query('PRAGMA quick_check')->fetchAll(PDO::FETCH_COLUMN);
        return $verdict === ['ok'];
    } catch (Throwable) {
        return false;
    } finally {
        $database = null;
    }
}

/** Whether a preview is seeded and whole, without taking its lock: cron asks this. */
function _stattic_spacepress_preview_ready(string $privateRoot, string $spaceId, string $versionId): bool
{
    $dir = _stattic_spacepress_preview_dir($privateRoot, $spaceId, $versionId);
    if (!is_dir($dir)) return false;
    $compiled = _stattic_spacepress_preview_compiled($privateRoot, $spaceId, $versionId);
    try {
        $state = _sf_sp_preview_read_state(_stattic_spacepress_preview_snapshot($dir, $versionId, $compiled === null ? null : _stattic_spacepress_manifest($compiled)));
        return $state['intact'];
    } catch (RuntimeException) {
        return false;
    }
}

/** Store the preview's phase, and keep the markers an older engine reads in step with it. */
function _stattic_spacepress_preview_store_state(string $dir, string $versionId, array $state): void
{
    if ($state['phase'] !== 'ready') @unlink($dir . '/ready.json');
    else _stattic_runtime_write_json_atomic($dir . '/ready.json', ['version_id' => $versionId, 'build' => $state['build']], true);
    _stattic_runtime_write_json_atomic($dir . '/state.json', ['version_id' => $versionId] + $state, true);
}

/**
 * Open one of the preview's lock files and lock it without waiting. Returns
 * the handle, or null when another request holds it or the file was replaced
 * (a prune removed the directory after this request opened it).
 *
 * @return resource|null
 */
function _stattic_spacepress_preview_lock_open(string $path, int $operation)
{
    $handle = @fopen($path, 'c');
    if ($handle === false) return null;
    if (!flock($handle, $operation | LOCK_NB) || !_stattic_spacepress_preview_lock_current($handle, $path)) {
        fclose($handle);
        return null;
    }
    return $handle;
}

/** @param resource $handle */
function _stattic_spacepress_preview_lock_current($handle, string $path): bool
{
    clearstatcache(true, $path);
    $held = fstat($handle);
    $named = @stat($path);
    return is_array($held) && is_array($named) && $held['ino'] === $named['ino'] && $held['dev'] === $named['dev'];
}

/** @param list<resource> $locks */
function _stattic_spacepress_preview_unlock(array $locks): void
{
    foreach ($locks as $lock) {
        if (!is_resource($lock)) continue;
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Bind the preview before WordPress loads, and decide who seeds it. Returns the
 * binding the database opener, the binder and the mount read from
 * $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'].
 *
 * Every request that serves the preview holds `.preview.lock` shared until it
 * ends. The one that seeds or repairs it holds it exclusive, with the older
 * engines' `.seed.lock`. A request that cannot have the lock it needs is
 * answered here, before WordPress or the provider's page cache run, so the
 * answer is never stored as a page and holds no PHP worker.
 */
function _stattic_spacepress_preview_bind(string $privateRoot, string $spaceId, string $versionId): array
{
    $compiled = _stattic_spacepress_preview_compiled($privateRoot, $spaceId, $versionId);
    $manifest = $compiled === null ? null : _stattic_spacepress_manifest($compiled);
    if ($compiled === null || $manifest === null || !_stattic_spacepress_finalized($compiled)) {
        throw new RuntimeException('This SpacePress version has not finalized.');
    }
    if (!is_file($compiled . '/variables-preview.json')) {
        // Versions finalized before previews had their own variables hold one
        // set that may be production's. They serve only on production.
        _stattic_problem_response(409, 'spacepress_preview_republish', 'Publish this version again to preview it.');
    }
    _stattic_spacepress_preview_require_platform($privateRoot);
    $dir = _stattic_spacepress_preview_dir($privateRoot, $spaceId, $versionId);
    _stattic_runtime_mkdir($dir);
    $binding = [
        'space_id' => $spaceId,
        'version_id' => $versionId,
        'dir' => $dir,
        'database' => $dir . '/' . STATTIC_SPACEPRESS_PREVIEW_DATABASE,
        'store' => $dir . '/store',
        'seeding' => false,
    ];
    $lock = _stattic_spacepress_preview_lock_open($dir . '/.preview.lock', LOCK_SH);
    if ($lock === null) _stattic_spacepress_preview_preparing();
    $locks = [$lock];
    $mode = 'shared';
    for (;;) {
        $snapshot = _stattic_spacepress_preview_snapshot($dir, $versionId, $manifest);
        $state = _sf_sp_preview_read_state($snapshot);
        $step = _sf_sp_preview_transition($state, ['type' => 'request', 'lock' => $mode, 'now' => time()]);
        switch ($step['decision']) {
            case 'serve':
                $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_LOCK'] = $locks;
                return _stattic_spacepress_preview_pinned($binding, _stattic_spacepress_preview_selected_manifest($snapshot, $state, $manifest));
            case 'repair_metadata':
                if ($snapshot['pinned_build'] === null) {
                    _stattic_runtime_write_json_atomic($dir . '/manifest.json', $manifest, true);
                }
                _stattic_spacepress_preview_store($compiled . '/store', $binding['store']);
                _stattic_spacepress_preview_store_state($dir, $versionId, [
                    'phase' => 'ready', 'build' => $state['build'], 'failures' => 0, 'retry_after' => null,
                ]);
                break;
            case 'unavailable':
                _stattic_spacepress_preview_unlock($locks);
                throw new RuntimeException('The SpacePress preview database or its ownership metadata is unavailable.');
            case 'escalate':
                // Converting a lock drops it first: whoever wins meanwhile works on it.
                $seedLock = flock($lock, LOCK_EX | LOCK_NB) && _stattic_spacepress_preview_lock_current($lock, $dir . '/.preview.lock')
                    ? _stattic_spacepress_preview_lock_open($dir . '/.seed.lock', LOCK_EX)
                    : null;
                if ($seedLock === null) {
                    _stattic_spacepress_preview_unlock($locks);
                    _stattic_spacepress_preview_preparing();
                }
                $locks[] = $seedLock;
                $mode = 'exclusive';
                break;
            case 'preparing':
                _stattic_spacepress_preview_unlock($locks);
                _stattic_spacepress_preview_preparing();
            case 'backoff':
                _stattic_spacepress_preview_unlock($locks);
                _stattic_spacepress_preview_seed_failed_response((int) $step['retry_after']);
            case 'finish_seed':
            case 'seed':
                $recovering = $step['decision'] === 'finish_seed';
                if ($snapshot['database_corrupt']) {
                    _stattic_spacepress_preview_preserve_corrupt_database($binding);
                }
                $seedManifest = _stattic_spacepress_preview_selected_manifest($snapshot, $state, $manifest);
                // The ready marker goes first so an older engine never
                // serves the database while the replacement seed starts.
                if (!$recovering) _stattic_spacepress_preview_store_state($dir, $versionId, $step['state']);
                $binding['manifest'] = $seedManifest;
                $binding['build'] = $seedManifest['build'];
                $binding['seeding'] = !$recovering;
                $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'] = $binding;
                $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_LOCK'] = $locks;
                $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_SEED'] = ['state' => $step['state'], 'started' => false, 'recovering' => $recovering];
                register_shutdown_function('_stattic_spacepress_preview_seed_shutdown');
                if (!$recovering) {
                    _stattic_spacepress_preview_reset($dir);
                    _stattic_runtime_write_private_string($dir . '/scope', bin2hex(random_bytes(16)), true);
                    _stattic_runtime_write_json_atomic($dir . '/manifest.json', $seedManifest, true);
                }
                _stattic_spacepress_preview_store($compiled . '/store', $binding['store']);
                return _stattic_spacepress_preview_scoped($binding);
            default:
                throw new LogicException('Unexpected SpacePress preview decision: ' . $step['decision']);
        }
    }
}

/** What a box needs to give a version a preview database of its own. */
function _stattic_spacepress_preview_require_platform(string $privateRoot): void
{
    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('SpacePress previews need PHP\'s pdo_sqlite extension on this box.');
    }
    if (!is_file(_stattic_spacepress_preview_plugin_root($privateRoot) . '/wp-includes/sqlite/db.php')) {
        throw new RuntimeException('SpacePress previews need the SQLite Database Integration plugin on this box.');
    }
}

/**
 * Open the preview's database inside WordPress's own boot, with no
 * wp-content/db.php of ours: a site keeps its own drop-in. Core runs
 * enable_loading_object_cache_dropin once, after it built $wpdb (with any
 * drop-in) and before the object cache or any query, so a preview's
 * connection replaces whichever one core built. Before WordPress loads, the
 * filter goes into $wp_filter, which core adopts when it loads plugin.php.
 * The binder refuses a request whose connection is not the preview's.
 */
function _stattic_spacepress_preview_hook_database(): void
{
    $open = static function ($enabled) {
        require_once __DIR__ . '/../wordpress/preview-db.php';
        return $enabled;
    };
    if (function_exists('add_filter')) {
        add_filter('enable_loading_object_cache_dropin', $open, PHP_INT_MIN);
        return;
    }
    $GLOBALS['wp_filter']['enable_loading_object_cache_dropin'][PHP_INT_MIN][] = ['function' => $open, 'accepted_args' => 1];
}

/** The manifest a serving request will bind after any metadata repair or seed. */
function _stattic_spacepress_preview_selected_manifest(array $snapshot, array $state, ?array $versionManifest): ?array
{
    $usePreview = $state['intact'] || $state['repair_metadata'] || $state['finish_seed'];
    if ($usePreview || !$state['protected']) {
        $usePin = $snapshot['pinned_build'] !== null && ($usePreview || $snapshot['database_corrupt']);
        return $usePin ? $snapshot['pinned_manifest'] : $versionManifest;
    }
    throw new RuntimeException('The SpacePress preview database or its ownership metadata is unavailable.');
}

function _stattic_spacepress_preview_build(?array $manifest): ?string
{
    $build = $manifest['build'] ?? null;
    return is_string($build) && preg_match('/\A[0-9a-f]{64}\z/D', $build) === 1 ? $build : null;
}

/** A seeded preview loads the build it seeded, whatever the version names now. */
function _stattic_spacepress_preview_pinned(array $binding, array $manifest): array
{
    $binding['manifest'] = $manifest;
    $binding['build'] = $manifest['build'];
    return _stattic_spacepress_preview_scoped($binding);
}

/** The table prefix and cache scope: 16 characters, inside WooCommerce's 20. */
function _stattic_spacepress_preview_scoped(array $binding): array
{
    $token = @file_get_contents($binding['dir'] . '/scope');
    if (!is_string($token) || preg_match('/\A[0-9a-f]{32}\z/D', $token) !== 1) {
        throw new RuntimeException('The SpacePress preview has no cache scope.');
    }
    $binding['scope'] = $token;
    $binding['prefix'] = 'sfp' . substr(hash('sha256', $binding['version_id'] . ':' . $token), 0, 12) . '_';
    return $binding;
}

/** A ready preview's driver reported SQLITE_CORRUPT or SQLITE_NOTADB. */
function _stattic_spacepress_preview_database_error(Throwable $error, string $path): void
{
    $preview = $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'] ?? null;
    if (!is_array($preview) || $preview['seeding'] || $path !== $preview['database']) return;
    for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
        if (!$cause instanceof PDOException || !is_int($cause->errorInfo[1] ?? null)) continue;
        // Extended SQLite codes carry the primary code in their low byte.
        if (!in_array($cause->errorInfo[1] & 0xff, [11, 26], true)) continue;
        _stattic_runtime_write_private_string($preview['dir'] . '/database-corrupt', $preview['scope'], true);
        _stattic_spacepress_preview_preparing();
    }
}

/** Keep the damaged database for recovery before resetting the preview. Both locks are held. */
function _stattic_spacepress_preview_preserve_corrupt_database(array $binding): void
{
    $scope = _stattic_spacepress_preview_scoped($binding)['scope'];
    $recovery = dirname($binding['dir'], 2) . '/preview-recovery/' . $binding['version_id'] . '/' . $scope;
    _stattic_runtime_mkdir($recovery);
    foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
        $source = $binding['database'] . $suffix;
        $destination = $recovery . '/' . STATTIC_SPACEPRESS_PREVIEW_DATABASE . $suffix;
        if (!is_file($source) && !is_link($source)) continue;
        if (!is_file($source) || is_link($source)) {
            throw new RuntimeException('Cannot preserve the damaged SpacePress preview database.');
        }
        if (!is_file($destination) && @link($source, $destination)) continue;
        $original = @stat($source);
        $preserved = @stat($destination);
        if (is_link($destination) || !is_array($original) || !is_array($preserved)
            || $original['dev'] !== $preserved['dev'] || $original['ino'] !== $preserved['ino']) {
            throw new RuntimeException('Cannot preserve the damaged SpacePress preview database.');
        }
    }
}

/** Reset the seed while keeping the directory, locks, state and user uploads. */
function _stattic_spacepress_preview_reset(string $dir): void
{
    foreach (['scope', 'manifest.json', 'store', 'database-corrupt', 'prebuilt'] as $entry) {
        _stattic_runtime_rm_recursive($dir . '/' . $entry);
    }
    foreach (['', '-wal', '-shm', '-journal', '.lock'] as $suffix) {
        $path = $dir . '/' . STATTIC_SPACEPRESS_PREVIEW_DATABASE . $suffix;
        if (!@unlink($path) && (file_exists($path) || is_link($path))) {
            throw new RuntimeException('Cannot reset the SpacePress preview database.');
        }
    }
}

/**
 * The preview's own SpacePress store: the version's content-addressed runtime,
 * app and build entries, linked, and an empty ready/. The production initialize
 * reads the version's own store, so a seeded preview never marks the build
 * ready for production, and the reverse.
 */
function _stattic_spacepress_preview_store(string $versionStore, string $previewStore): void
{
    _stattic_runtime_mkdir($previewStore . '/ready');
    foreach (['runtime', 'app', 'build'] as $entry) {
        $target = realpath($versionStore . '/' . $entry);
        $link = $previewStore . '/' . $entry;
        if (is_dir($link)) continue;
        if (!is_string($target) || !is_dir($target) || !@symlink($target, $link)) {
            throw new RuntimeException('Cannot prepare the SpacePress preview store.');
        }
    }
}

function _stattic_spacepress_preview_preparing(): never
{
    $headers = ['Retry-After' => '2', 'Cache-Control' => 'no-store'];
    $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
    if (str_contains($accept, 'text/html')) {
        _stattic_response_send(503, '<!doctype html><meta charset="utf-8"><meta http-equiv="refresh" content="2">'
            . '<title>Preparing this preview</title><p>Preparing this preview. This page reloads by itself.</p>',
            'text/html; charset=utf-8', $headers);
    }
    _stattic_problem_response(503, 'spacepress_preview_preparing', 'This preview is being prepared. Retry shortly.', [], $headers);
}

/**
 * Where the box keeps the pinned SQLite Database Integration plugin, in the
 * site's wp-content. This runs before WordPress defines
 * WP_CONTENT_DIR; the private root is `<site>/.stattic/storage`.
 */
function _stattic_spacepress_preview_plugin_root(string $privateRoot): string
{
    return dirname($privateRoot, 2) . '/wp-content/plugins/' . STATTIC_SPACEPRESS_PREVIEW_PLUGIN;
}

/**
 * The seeding request, once WordPress has loaded: install the app and run its
 * seed into the preview database, then mark the preview ready. A failed seed
 * leaves nothing behind, and the next request tries again after a backoff.
 */
function _stattic_spacepress_preview_seed(): void
{
    $binding = $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'] ?? null;
    $seed = $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_SEED'] ?? null;
    if (!is_array($binding) || !is_array($seed) || $seed['started']) return;
    $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_SEED']['started'] = true;
    try {
        if (!$seed['recovering']) {
            $loader = _stattic_spacepress_loader_class();
            $loader::initialize($binding['store'], $binding['build']);
        }
        // A seeded preview schedules core's update checks. Previews never
        // call wordpress.org.
        foreach (['wp_version_check', 'wp_update_plugins', 'wp_update_themes'] as $hook) wp_clear_scheduled_hook($hook);
        if (!_stattic_spacepress_preview_database_sound($binding['database'])) {
            throw new RuntimeException('The seeded preview database failed its integrity check.');
        }
        $step = _sf_sp_preview_transition($seed['state'], ['type' => 'seed_succeeded', 'build' => $binding['build']]);
        _stattic_spacepress_preview_store_state($binding['dir'], $binding['version_id'], $step['state']);
    } catch (Throwable $failure) {
        error_log('SpacePress preview seed failed: ' . $failure->getMessage());
        $retryAfter = _stattic_spacepress_preview_seed_abandon();
        _stattic_spacepress_preview_seed_failed_response($retryAfter);
    }
    unset($GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_SEED']);
    $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW']['seeding'] = false;
    // The rest of the request serves the preview it seeded, as a reader. On
    // Linux the change is not atomic; a prune that wins the gap removes a
    // preview no route serves.
    $locks = $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_LOCK'] ?? [];
    if (isset($locks[0]) && is_resource($locks[0])) flock($locks[0], LOCK_SH);
    _stattic_spacepress_preview_unlock(array_slice($locks, 1));
    $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_LOCK'] = array_slice($locks, 0, 1);
}

/**
 * A seed that did not record its outcome: remove what it wrote, and record a
 * failure that waits out a backoff. That holds whether the seed itself failed
 * or the request ended earlier, while WordPress booted (a plugin that exits,
 * a fatal error). Returns the seconds until the next seed may run.
 */
function _stattic_spacepress_preview_seed_abandon(): int
{
    $binding = $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'] ?? null;
    $seed = $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_SEED'] ?? null;
    unset($GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_SEED']);
    if (!is_array($binding) || !is_array($seed)) return 0;
    $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW']['seeding'] = false;
    if (isset($GLOBALS['wpdb']) && is_object($GLOBALS['wpdb']) && method_exists($GLOBALS['wpdb'], 'close')) $GLOBALS['wpdb']->close();
    $now = time();
    try {
        // Keep the existing database and receipt if this repair was interrupted too.
        if ($seed['recovering']) return SF_SP_PREVIEW_RETRY_BASE_SECONDS;
        $state = _sf_sp_preview_transition($seed['state'], ['type' => 'seed_failed', 'now' => $now])['state'];
        _stattic_spacepress_preview_reset($binding['dir']);
        _stattic_spacepress_preview_store_state($binding['dir'], $binding['version_id'], $state);
    } finally {
        _stattic_spacepress_preview_unlock($GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_LOCK'] ?? []);
        unset($GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_LOCK']);
    }
    return is_int($state['retry_after']) ? max(1, $state['retry_after'] - $now) : 0;
}

/** Registered while a request seeds: a fatal error or an exit() mid-seed still records it. */
function _stattic_spacepress_preview_seed_shutdown(): void
{
    $seed = $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_SEED'] ?? null;
    if (!is_array($seed)) return;
    $error = error_get_last();
    error_log(($seed['started'] ? 'SpacePress preview seed stopped before it finished' : 'SpacePress preview request ended before its seed began')
        . (is_array($error) ? ': ' . $error['message'] : '.'));
    _stattic_spacepress_preview_seed_abandon();
}

function _stattic_spacepress_preview_seed_failed_response(int $retryAfter): never
{
    _stattic_problem_response(503, 'spacepress_preview_seed_failed', 'This preview could not be prepared. Reload to try again.', [], [
        'Retry-After' => (string) max(1, $retryAfter),
        'Cache-Control' => 'no-store',
    ]);
}

/**
 * The box's active plugins, read from its MySQL options with a connection of
 * their own: a preview's database has no platform plugin list, and production
 * fixes it. The connection runs this one query and is closed.
 */
function _stattic_spacepress_preview_box_plugins(string $boxPrefix): array
{
    if (preg_match('/\A[A-Za-z0-9_]+\z/D', $boxPrefix) !== 1) throw new RuntimeException('Invalid box table prefix.');
    $box = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    try {
        $value = $box->get_var("SELECT option_value FROM `{$boxPrefix}options` WHERE option_name = 'active_plugins' LIMIT 1");
        if ($box->last_error !== '') throw new RuntimeException('Cannot read the box plugin list.');
    } finally {
        $box->close();
    }
    $plugins = is_string($value) ? maybe_unserialize($value) : [];
    return is_array($plugins) ? array_values(array_filter($plugins, 'is_string')) : [];
}

/**
 * Remove the preview directories of versions no route or version hostname
 * serves any more. Runs after every routing change; a version's preview goes
 * with its last hostname.
 */
function _stattic_spacepress_preview_prune(string $privateRoot, string $spaceId, array $publishedVersions): void
{
    $previews = $privateRoot . '/spaces/' . $spaceId . '/previews';
    if (!is_dir($previews)) return;
    $spaceRoot = _stattic_space_root($privateRoot, $spaceId);
    $intent = _stattic_runtime_space_routing_doc($spaceRoot, 'intent') ?? ['routes' => []];
    $tombstones = array_fill_keys(array_filter((_stattic_runtime_space_routing_doc($spaceRoot, 'tombstones') ?? [])['hostnames'] ?? [], 'is_string'), true);
    // A source pointer may have moved while the published route is on hold.
    $served = array_fill_keys(array_filter($publishedVersions, 'is_string'), true);
    foreach ($intent['routes'] as $route) {
        $target = is_array($route) && is_array($route['target'] ?? null) ? $route['target'] : [];
        if (($target['type'] ?? null) === 'version' && is_string($target['version_id'] ?? null)
            && !isset($tombstones[(string) ($route['hostname'] ?? '')])) {
            $served[$target['version_id']] = true;
        }
    }
    foreach (glob($spaceRoot . '/routes/*.json') ?: [] as $pointer) {
        $route = _stattic_runtime_read_json($pointer);
        // A pointer that exists but can't be read might name any version:
        // delete nothing rather than a preview a route still serves.
        if (!is_array($route) || !is_string($route['version_id'] ?? null)) return;
        $served[$route['version_id']] = true;
    }
    foreach (scandir($previews) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        // What a prune that died mid-removal left.
        if (str_starts_with($entry, '.pruned-')) {
            _stattic_runtime_rm_recursive($previews . '/' . $entry);
            continue;
        }
        if (isset($served[$entry]) || !_stattic_id_valid($entry)) continue;
        _stattic_spacepress_preview_prune_one($previews, $entry);
    }
}

/**
 * Remove one preview no route serves, unless a request still serves or seeds
 * it: each holds `.preview.lock` (and an older engine's seed `.seed.lock`), so
 * it goes next time. The directory moves aside before it is removed, so a
 * request that arrives meanwhile starts a new preview rather than reading a
 * half-removed one.
 */
function _stattic_spacepress_preview_prune_one(string $previews, string $versionId): void
{
    $dir = $previews . '/' . $versionId;
    $locks = [];
    foreach (STATTIC_SPACEPRESS_PREVIEW_LOCKS as $name) {
        $lock = _stattic_spacepress_preview_lock_open($dir . '/' . $name, LOCK_EX);
        if ($lock === null) break;
        $locks[] = $lock;
    }
    try {
        $step = _sf_sp_preview_transition(
            ['phase' => 'unseeded'],
            ['type' => 'prune', 'lock' => count($locks) === count(STATTIC_SPACEPRESS_PREVIEW_LOCKS) ? 'exclusive' : 'busy'],
        );
        if ($step['decision'] !== 'prune') return;
        _stattic_spacepress_preview_store_state($dir, $versionId, $step['state']);
        $aside = $previews . '/.pruned-' . $versionId . '-' . bin2hex(random_bytes(4));
        if (!@rename($dir, $aside)) return;
        _stattic_runtime_rm_recursive($aside);
    } finally {
        _stattic_spacepress_preview_unlock($locks);
    }
}

/**
 * Bind WordPress to the preview before plugins load (from
 * `_stattic_spacepress_bind_wordpress`). The opener already opened the
 * preview's SQLite database under its prefix; this scopes the object cache to
 * that prefix, keeps only the platform plugins an app needs (never the site's
 * Jetpack or WooCommerce, which would act as the live site), keeps links on the
 * preview's own host, and while seeding installs WordPress's tables.
 */
function _stattic_spacepress_preview_bind_wordpress(array $preview): void
{
    global $wpdb, $wp_object_cache;
    require_once __DIR__ . '/wordpress-scope.php';
    require_once __DIR__ . '/wordpress-cache-scope.php';
    if (!($wpdb instanceof Spacefast_Preview_SQLite_DB)) {
        throw new RuntimeException('The SpacePress preview database did not load.');
    }
    if (did_action('plugins_loaded') > 0 || isset($GLOBALS['current_user']) || isset($GLOBALS['wp_roles'])) {
        throw new RuntimeException('A SpacePress preview must bind WordPress before plugins and identity bootstrap.');
    }
    $scope = $preview['prefix'];
    if (is_object($wp_object_cache) && !$wp_object_cache instanceof Spacefast_Zero_Cache) {
        $wp_object_cache = new Spacefast_Zero_Cache($wp_object_cache, $scope);
    }
    $allowed = ['secure-custom-fields', 'action-scheduler', 'mcp-adapter', 'polylang'];
    $platform = array_values(array_filter(
        _stattic_spacepress_preview_box_plugins($wpdb->spacefast_box_prefix),
        static fn (string $plugin): bool => in_array(explode('/', $plugin)[0], $allowed, true),
    ));
    add_filter('pre_option_active_plugins', static fn (): array => $platform);
    add_filter('pre_site_option_active_sitewide_plugins', static fn (): array => []);
    // Action Scheduler's async runner posts to admin-ajax.php, in the visitor
    // lane and its access rules. Its queue runs from core's cron instead.
    add_filter('action_scheduler_allow_async_request_runner', '__return_false');
    // The seed clears core's update checks, and core schedules them again on
    // every init. A preview never calls wordpress.org.
    remove_action('init', 'wp_schedule_update_checks');
    // A preview's links stay on the preview's own host, never the production
    // domain, and never the host its database was installed under.
    remove_filter('home_url', 'spacefast_content_public_url', 1);
    add_filter('home_url', 'spacefast_content_request_url', 1);
    $origin = static fn (): string => rtrim((string) spacefast_content_request_url('/'), '/');
    add_filter('option_home', $origin);
    add_filter('option_siteurl', $origin);
    add_filter('upload_dir', 'spacefast_content_scope_upload_dir');
    // The opener creates the options table before core's installed check, so
    // a preview installs its WordPress tables while it has no posts table.
    $installed = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($scope . 'posts'))) !== null;
    if ($preview['seeding'] === true && !$installed) {
        require_once ABSPATH . 'wp-admin/includes/schema.php';
        foreach (explode(';', wp_get_db_schema('all')) as $query) {
            if (trim($query) === '') continue;
            $wpdb->query(preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', trim($query)));
            if ($wpdb->last_error !== '') throw new RuntimeException('Cannot create the preview WordPress tables: ' . $wpdb->last_error);
        }
        // A preview starts from the engine's managed theme, not the site's.
        if (!defined('WP_DEFAULT_THEME')) define('WP_DEFAULT_THEME', 'spacefast-managed');
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        populate_options();
        update_option('home', 'http://localhost');
        update_option('siteurl', 'http://localhost');
        update_option('blog_public', 0);
        update_option('permalink_structure', '/%postname%/');
        populate_roles();
        $installed = true;
    }
    if (!$installed) {
        throw new RuntimeException('The SpacePress preview database has not been seeded.');
    }
}
