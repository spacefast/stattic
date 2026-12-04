<?php
declare(strict_types=1);

// SpacePress core PHP runtime on Atomic's native `$table_prefix`.
//
// 1 Space = 1 Atomic instance: SpacePress production requests follow Atomic's
// injected `$table_prefix` from `wp-config.php` and never strip Jetpack,
// WooCommerce, or other site plugins from `active_plugins`. Legacy `sfz_<24hex>_`
// prefix isolation lives exclusively in `engine/deprecated/zero-v2/` for
// pre-cutover Spaces or boxes carrying an explicit `legacyPrefix` flag.

require_once __DIR__ . '/spacepress-lifecycle-machine.php';

const SPACEFAST_SPACEPRESS_MANIFEST_FORMAT = 'spacepress.hosted.v1';
const SPACEFAST_TYPEDPRESS_LEGACY_MANIFEST_FORMAT = 'typedpress.hosted.v1';
const SPACEFAST_SPACEPRESS_API_NAMESPACE = 'spacepress/v1';
const SPACEFAST_SPACEPRESS_IDENTITY_API_NAMESPACE = 'spacepress-identity/v1';
const SPACEFAST_SPACEPRESS_API_PREFIX = '/wp-json/spacepress/v1';
const SPACEFAST_SPACEPRESS_IDENTITY_API_PREFIX = '/wp-json/spacepress-identity/v1';
const SPACEFAST_SPACEPRESS_AUTH_PREFIX = '/__spacefast/auth';
const SPACEFAST_SPACEPRESS_ASSETS_URL = '/wp-content/spacepress-assets';
const SPACEFAST_SPACEPRESS_UPLOADS_ASSETS_URL = '/wp-content/uploads/a/sp';
// SpacePress names its host only through this label ("Managed by Spacefast").
const SPACEFAST_SPACEPRESS_HOST_LABEL = 'Spacefast';

/** Whether `$manifest` is a pre-cutover `typedpress.hosted.v1` build. */
function _stattic_spacepress_is_legacy_typedpress(?array $manifest): bool
{
    return is_array($manifest)
        && ($manifest['format'] ?? null) === SPACEFAST_TYPEDPRESS_LEGACY_MANIFEST_FORMAT;
}

/**
 * Whether this SpacePress Space keeps pre-cutover `sfz_<sha>_` table isolation
 * (migrated `tp_v1`, upgraded `v2`, or legacy `typedpress.hosted.v1` builds).
 */
function _stattic_spacepress_uses_legacy_prefix(?array $manifest, array $serving = []): bool
{
    return !empty($GLOBALS['SPACEFAST_SPACEPRESS_LEGACY_PREFIX'])
        || ($manifest['legacyPrefix'] ?? false) === true
        || _stattic_spacepress_is_legacy_typedpress($manifest)
        || ($serving['legacy_prefix'] ?? false) === true
        || ($serving['zero_generation'] ?? null) === 'tp_v1';
}

/** Parse a compiled SpacePress manifest, or return null if absent/not SpacePress. */
function _stattic_spacepress_manifest(string $compiledRoot): ?array
{
    $manifestPath = $compiledRoot . '/manifest.json';
    if (!is_file($manifestPath)) {
        return null;
    }
    $raw = file_get_contents($manifestPath);
    if (!is_string($raw)) {
        return null;
    }
    $manifest = json_decode($raw, true, 512);
    $format = is_array($manifest) ? ($manifest['format'] ?? null) : null;
    return ($format === SPACEFAST_SPACEPRESS_MANIFEST_FORMAT
        || $format === SPACEFAST_TYPEDPRESS_LEGACY_MANIFEST_FORMAT)
        ? $manifest
        : null;
}

/** Locate the compiled SpacePress root inside a version directory, or null. */
function _stattic_spacepress_version_root(string $versionRoot, bool $refresh = false): ?string
{
    static $cache = [];
    if (!$refresh && array_key_exists($versionRoot, $cache)) {
        return $cache[$versionRoot];
    }
    foreach (['/.spacepress-compiled', '/.zero-compiled'] as $suffix) {
        $candidate = $versionRoot . $suffix;
        if (_stattic_spacepress_manifest($candidate) !== null) {
            return $cache[$versionRoot] = $candidate;
        }
    }
    return $cache[$versionRoot] = null;
}

/** Read the compiled SpacePress manifest for a version directory, or null. */
function _stattic_spacepress_version_manifest(string $versionRoot): ?array
{
    $root = _stattic_spacepress_version_root($versionRoot);
    return $root === null ? null : _stattic_spacepress_manifest($root);
}

/**
 * Whether this Space has app-owned user accounts (either Space Users enabled on
 * the Space config or a compiled SpacePress app declaring an auth/identity
 * collection).
 */
function _stattic_spacepress_has_app_accounts(array $serving, ?array $manifest = null): bool
{
    if (($serving['users']['enabled'] ?? false) === true) {
        return true;
    }
    if (is_array($manifest)) {
        if (($manifest['summary']['identity'] ?? false) === true) {
            return true;
        }
        if (($manifest['identity'] ?? false) === true) {
            return true;
        }
    }
    return false;
}

/**
 * Where a SpacePress build's browser files live on disk: the Space's private
 * storage, never the public document root. Atomic's Nginx serves anything
 * under `wp-content/` itself, before `serve.php` runs, so a copy there would
 * be readable on a private Space, behind a gated path, and on version and
 * preview hosts. `SP_ASSETS_URL` still names them; PHP answers it after the
 * access check (_stattic_spacepress_try_serve_asset).
 */
function _stattic_spacepress_assets_dir(string $privateRoot, string $spaceId): string
{
    $root = rtrim($privateRoot, '/');
    return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $spaceId) === 1
        ? $root . '/spaces/' . $spaceId . '/spacepress-assets'
        : $root . '/spacepress-assets';
}

/**
 * Remove a stale public-docroot directory or symlink without following links.
 * Returns true only if the path existed and is gone afterwards, false when
 * already absent (one stat on the common absent path) or if removal failed.
 */
function _stattic_spacepress_remove_docroot_tree(string $path): bool
{
    if (!is_link($path) && !file_exists($path)) {
        return false;
    }
    $remove = static function (string $entry) use (&$remove): void {
        // A link is removed, never followed: it may point anywhere.
        if (is_link($entry) || !is_dir($entry)) {
            @unlink($entry);
            return;
        }
        foreach (scandir($entry) ?: [] as $child) {
            if ($child !== '.' && $child !== '..') {
                $remove($entry . '/' . $child);
            }
        }
        @rmdir($entry);
    };
    $remove($path);
    clearstatcache(true, $path);
    return !is_link($path) && !file_exists($path);
}

/**
 * Remove the public-docroot asset copy earlier engines placed under
 * `wp-content/spacepress-assets`. It only ever mirrored bytes the version store
 * still holds, and while it exists Nginx serves it past every access rule, so
 * a Space that turns private must not keep it. One stat when absent.
 */
function _stattic_spacepress_retire_public_assets(string $privateRoot): void
{
    if ($privateRoot === '') {
        return;
    }
    _stattic_spacepress_remove_docroot_tree(dirname(rtrim($privateRoot, '/'), 2) . '/wp-content/spacepress-assets');
}

/**
 * Pending live-DB prebuilt reset marker in the live Space's private storage.
 * Written before deleting the legacy public-docroot prebuilt tree so a preview,
 * initializing, or non-prebuilt request can retire the public directory
 * immediately while leaving the live `Prebuilt::forget()` reset pending for the
 * next live request with active prebuilt pages.
 */
function _stattic_spacepress_prebuilt_reset_marker(string $privateRoot, string $spaceId): ?string
{
    if ($privateRoot === '' || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $spaceId) !== 1) {
        return null;
    }
    return rtrim($privateRoot, '/') . '/spaces/' . $spaceId . '/spacepress-prebuilt-reset.pending';
}

function _stattic_spacepress_write_prebuilt_reset_marker(string $privateRoot, string $spaceId): bool
{
    $marker = _stattic_spacepress_prebuilt_reset_marker($privateRoot, $spaceId);
    if ($marker === null) {
        return false;
    }
    if (is_file($marker)) {
        return true;
    }
    if (!is_dir($privateRoot)) {
        return false;
    }
    require_once __DIR__ . '/storage.php';
    try {
        _stattic_runtime_write_private_string($marker, "1\n", true);
        return true;
    } catch (StatticRuntimePrivateStorageUnavailable) {
        return false;
    }
}

/**
 * Remove the public-docroot prebuilt HTML cache earlier engines placed under
 * `wp-content/cache/spacepress-prebuilt`. `sp_prebuilt_dir` moves prebuilt
 * files into private storage, and stale copies under `wp-content/` would
 * otherwise remain reachable directly via Nginx.
 *
 * When a legacy tree exists, durably writes the live Space's pending-reset
 * marker first (when `$spaceId` is known) and deletes the legacy tree only once
 * the marker is recorded or when already on a live bind (`$liveBind === true`).
 * Returns true only if the legacy tree existed and is gone afterwards. One stat
 * when absent.
 */
function _stattic_spacepress_retire_public_prebuilt(
    string $privateRoot,
    string $spaceId = '',
    bool $liveBind = false
): bool {
    if ($privateRoot === '') {
        return false;
    }
    $legacy = dirname(rtrim($privateRoot, '/'), 2) . '/wp-content/cache/spacepress-prebuilt';
    if (!is_link($legacy) && !file_exists($legacy)) {
        return false;
    }
    $marker = _stattic_spacepress_prebuilt_reset_marker($privateRoot, $spaceId);
    $hadMarker = $marker !== null && is_file($marker);
    $markerWritten = $marker !== null
        ? ($hadMarker || _stattic_spacepress_write_prebuilt_reset_marker($privateRoot, $spaceId))
        : false;
    if ($marker !== null && !$markerWritten && !$liveBind) {
        return false;
    }
    $removed = _stattic_spacepress_remove_docroot_tree($legacy);
    if (!$removed) {
        if (!$hadMarker && $markerWritten && $marker !== null) {
            @unlink($marker);
        }
        return false;
    }
    return true;
}

/** Define SpacePress host constants before the app loader runs. */
function _stattic_spacepress_define_host_constants(string $privateRoot): void
{
    if (!defined('SP_API_NAMESPACE')) {
        define('SP_API_NAMESPACE', SPACEFAST_SPACEPRESS_API_NAMESPACE);
    }
    if (!defined('SP_IDENTITY_API_NAMESPACE')) {
        define('SP_IDENTITY_API_NAMESPACE', SPACEFAST_SPACEPRESS_IDENTITY_API_NAMESPACE);
    }
    if (!defined('SP_API_PREFIX')) {
        define('SP_API_PREFIX', SPACEFAST_SPACEPRESS_API_PREFIX);
    }
    if (!defined('SP_AUTH_PREFIX')) {
        define('SP_AUTH_PREFIX', SPACEFAST_SPACEPRESS_AUTH_PREFIX);
    }
    if (!defined('SP_HOST_LABEL')) {
        define('SP_HOST_LABEL', SPACEFAST_SPACEPRESS_HOST_LABEL);
    }
    if (!defined('SP_ASSETS_DIR')) {
        $spaceId = (string) ($GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT']['space_id'] ?? ($GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] ?? ''));
        define('SP_ASSETS_DIR', _stattic_spacepress_assets_dir($privateRoot, $spaceId));
    }
    _stattic_spacepress_retire_public_assets($privateRoot);
    if (!defined('SP_ASSETS_URL')) {
        $serving = is_array($GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT']['serving'] ?? null)
            ? $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT']['serving']
            : [];
        define('SP_ASSETS_URL', _stattic_spacepress_uploads_assets_url($privateRoot, $serving));
    }
}

/**
 * Use `/wp-content/uploads/a/sp` for SpacePress browser bundles when the
 * hardlinked uploads asset pool is present AND safe for this Space's privacy
 * posture (public Space or Atomic `privacy_model=wp_uploads` active).
 * Otherwise stay on the PHP-gated `SPACEFAST_SPACEPRESS_ASSETS_URL`.
 */
function _stattic_spacepress_uploads_assets_url(string $privateRoot, array $serving = []): string
{
    if ($privateRoot === '') {
        return SPACEFAST_SPACEPRESS_ASSETS_URL;
    }
    $uploadsSpDir = dirname(rtrim($privateRoot, '/'), 2) . SPACEFAST_SPACEPRESS_UPLOADS_ASSETS_URL;
    if (!is_dir($uploadsSpDir)) {
        return SPACEFAST_SPACEPRESS_ASSETS_URL;
    }
    $uploadsGuarded = defined('AT_PRIVACY_MODEL') && AT_PRIVACY_MODEL === 'wp_uploads';
    if ($uploadsGuarded) {
        return SPACEFAST_SPACEPRESS_UPLOADS_ASSETS_URL;
    }
    // Require unrestricted site-wide public access (not merely any partial public grant).
    $unrestrictedPublic = function_exists('_stattic_runtime_config_allows_public_uploads')
        ? _stattic_runtime_config_allows_public_uploads($serving)
        : (($serving['public_exposure']['public'] ?? false) === true
            && ($serving['anonymous_expires_at'] ?? null) === null
            && ($serving['content_types'] ?? null) === null
            && (($serving['authorization']['fence'] ?? null) === 'none')
            && (($serving['authorization']['spaceClaimed'] ?? false) === true));
    if ($unrestrictedPublic) {
        return SPACEFAST_SPACEPRESS_UPLOADS_ASSETS_URL;
    }
    return SPACEFAST_SPACEPRESS_ASSETS_URL;
}

/**
 * Select a SpacePress build for this request before WordPress boots.
 * Returns false when the version does not contain a SpacePress build.
 */
function _stattic_spacepress_select(
    string $privateRoot,
    string $spaceId,
    string $versionId,
    array $authority = [],
    bool $initializing = false
): bool {
    $versionRoot = $privateRoot . '/spaces/' . $spaceId . '/versions/' . $versionId;
    $root = _stattic_spacepress_version_root($versionRoot);
    if ($root === null) {
        return false;
    }
    if (!$initializing) {
        require_once __DIR__ . '/artifacts.php';
        if (_stattic_version_finalize_state($versionRoot) === 'pending') {
            throw new RuntimeException('The version is still committing finalize artifacts.');
        }
    }
    // A version on a version or branch hostname is a preview with a database
    // of its own, unless it is the version in production.
    require_once __DIR__ . '/spacepress-preview.php';
    $preview = !$initializing && _stattic_spacepress_is_preview($privateRoot, $spaceId, $versionId, $authority);
    $generation = is_string($authority['zero_generation'] ?? null) ? $authority['zero_generation'] : 'none';
    if (!$initializing && !$preview && in_array($generation, ['legacy_0_8', 'v2'], true)) {
        throw new RuntimeException('This Space belongs to a legacy Zero runtime generation.');
    }
    if (isset($GLOBALS['SPACEFAST_SPACEPRESS_ROOT']) && $GLOBALS['SPACEFAST_SPACEPRESS_ROOT'] !== $root) {
        throw new RuntimeException('Only one SpacePress version may load in a request.');
    }
    if (!$initializing && !$preview && !is_file($root . '/ready.json')) {
        throw new RuntimeException('SpacePress initialization is incomplete.');
    }
    if ($preview && !isset($GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'])) {
        $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'] = _stattic_spacepress_preview_bind($privateRoot, $spaceId, $versionId);
        _stattic_spacepress_preview_hook_database();
    }
    $previousContext = is_array($GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT'] ?? null)
        ? $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT']
        : [];
    $GLOBALS['SPACEFAST_SPACEPRESS_ROOT'] = $root;
    $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT'] = [
        'private_root' => $privateRoot,
        'space_id' => $spaceId,
        'version_id' => $versionId,
        'version_root' => $versionRoot,
        'compiled_root' => $root,
        'serving' => $authority,
        'initializing' => $initializing,
    ] + (array_key_exists('html_insert_payload', $previousContext)
        ? ['html_insert_payload' => $previousContext['html_insert_payload']]
        : []);
    $GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] = $spaceId;
    $GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'] = $privateRoot;
    return true;
}

/**
 * Bind SpacePress to WordPress on Atomic's native `$table_prefix`.
 *
 * Intentionally preserves `$wpdb->prefix`, `$table_prefix`, and `active_plugins`
 * so Jetpack (VideoPress, Akismet, Monitor, Stats, Mail), WooCommerce, a
 * site's `wp-content/db.php`, and `wp-cli` share one WordPress.
 */
function _stattic_spacepress_bind_wordpress(): void
{
    $root = $GLOBALS['SPACEFAST_SPACEPRESS_ROOT'] ?? null;
    if (!is_string($root)) {
        return;
    }
    require_once __DIR__ . '/wordpress-scope.php';
    $context = is_array($GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT'] ?? null)
        ? $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT']
        : [];
    $privateRoot = (string) ($context['private_root'] ?? ($GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'] ?? ''));
    $spaceId = (string) ($context['space_id'] ?? ($GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] ?? ''));
    $serving = is_array($context['serving'] ?? null) ? $context['serving'] : [];

    _stattic_spacepress_define_host_constants($privateRoot);

    // Opt-in for pre-cutover `tp_v1` / upgraded `v2` boxes carrying legacy
    // `sfz_<sha>_` table isolation (`typedpress.hosted.v1` or `legacy_prefix`).
    $initializing = ($context['initializing'] ?? false) === true;
    $manifest = _stattic_spacepress_manifest($root);
    // A preview runs on its own SQLite database and never on the site's tables,
    // legacy prefix or not.
    $preview = $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'] ?? null;
    $legacyPrefix = !is_array($preview) && _stattic_spacepress_uses_legacy_prefix($manifest, $serving);
    if ($legacyPrefix && $spaceId !== '') {
        require_once __DIR__ . '/../deprecated/zero-v2/zero-v2-scope.php';
        _stattic_zero_v2_bind_legacy_prefix($spaceId, $initializing);
    }

    // Two Factor is installed on SpacePress boxes without being globally active
    // (box-plugins.ts): load it directly on `muplugins_loaded` for SpacePress
    // requests without filtering `active_plugins`, so site plugins stay untouched
    // and Two Factor can never be written back as globally active.
    if (function_exists('add_action')) {
        add_action('muplugins_loaded', static function (): void {
            if (defined('TWO_FACTOR_VERSION') || !defined('WP_PLUGIN_DIR')) {
                return;
            }
            $twoFactorFile = WP_PLUGIN_DIR . '/two-factor/two-factor.php';
            if (is_file($twoFactorFile)) {
                require_once $twoFactorFile;
            }
        }, 1);
    }

    $liveBind = !is_array($preview) && !$initializing;
    $retiredLegacyPrebuilt = _stattic_spacepress_retire_public_prebuilt($privateRoot, $spaceId, $liveBind);

    if (function_exists('add_filter')) {
        add_filter('sp_api_namespace', static fn (): string => SP_API_NAMESPACE);
        add_filter('sp_identity_api_namespace', static fn (): string => SP_IDENTITY_API_NAMESPACE);
        add_filter('sp_api_prefix', static fn (): string => SP_API_PREFIX);
        add_filter('sp_auth_prefix', static fn (): string => SP_AUTH_PREFIX);
        add_filter('sp_assets_dir', static fn (): string => SP_ASSETS_DIR);
        add_filter('sp_assets_url', static fn (): string => SP_ASSETS_URL);
        if ($privateRoot !== '' && $spaceId !== '') {
            require_once __DIR__ . '/storage.php';
            $prebuiltDir = is_array($preview) && is_string($preview['dir'] ?? null) && $preview['dir'] !== ''
                ? $preview['dir'] . '/prebuilt'
                : _stattic_space_root($privateRoot, $spaceId) . '/spacepress-prebuilt';
            add_filter('sp_prebuilt_dir', static fn (): string => $prebuiltDir);
        }
        if ($liveBind && function_exists('add_action')) {
            $resetMarker = _stattic_spacepress_prebuilt_reset_marker($privateRoot, $spaceId);
            $hasPendingReset = $resetMarker !== null && is_file($resetMarker);
            if ($retiredLegacyPrebuilt || $hasPendingReset) {
                // Run on `init` priority 5, strictly ahead of `Prebuilt::boot()`'s
                // scheduler, so clearing the live build-state option enqueues a
                // rebuild into the private prebuilt directory on this request once
                // `Prebuilt` is active on the live database.
                add_action('init', static function () use ($resetMarker): void {
                    if (
                        !class_exists('\SpacePress\Render\Prebuilt', false)
                        || !method_exists('\SpacePress\Render\Prebuilt', 'forget')
                        || (method_exists('\SpacePress\Render\Prebuilt', 'active') && !\SpacePress\Render\Prebuilt::active())
                    ) {
                        return;
                    }
                    \SpacePress\Render\Prebuilt::forget();
                    if ($resetMarker !== null && is_file($resetMarker)) {
                        @unlink($resetMarker);
                    }
                }, 5, 0);
            }
        }
        // No document-root links to the app's `public/` files: Nginx would
        // serve them past the access check. Finalize already publishes
        // `public/*` as the Space's own files, which serve.php gates.
        add_filter('tp_public_root', static fn (): string => '');
        add_filter('sp_public_root', static fn (): string => '');
        add_filter('sp_mail_transport', static fn (mixed $accepted, array $message): bool => _stattic_spacepress_mail_transport($message), 10, 2);
        add_filter('tp_mail_transport', static fn (mixed $accepted, array $message): bool => _stattic_spacepress_mail_transport($message), 10, 2);
        _stattic_spacepress_guard_wp_mail();
        add_filter('sp_connectors_call', '_stattic_spacepress_connectors_call', 10, 5);
        add_action('sp_log', '_stattic_spacepress_log', 10, 3);
        if (!$initializing) {
            require_once __DIR__ . '/spacepress-page-log.php';
        }

        add_filter('site_url', 'spacefast_content_request_url', 1);
        add_filter('home_url', 'spacefast_content_public_url', 1);
        add_filter('rest_url', 'spacefast_content_request_url', 1);
    }

    // A preview never charges a live card, delivers a webhook or mails a
    // customer (shared/preview.php).
    $versionId = (string) ($context['version_id'] ?? '');
    if ($privateRoot !== '' && $spaceId !== '' && $versionId !== '') {
        require_once __DIR__ . '/preview.php';
        try {
            // A request bound to a preview database is a preview, even if a
            // promote moved the production route since it was bound.
            $isPreview = is_array($preview) || _stattic_spacepress_serving_lane($privateRoot, $spaceId, $versionId) === 'preview';
        } catch (RuntimeException) {
            // No evidence this is live: hold its side effects rather than
            // refuse the request or let a preview send.
            $isPreview = true;
        }
        if ($isPreview) {
            // The set this request resolved: a preview database's own, else the version's.
            $variablesFile = $root . (is_array($preview) ? '/variables-preview.json' : '/variables.json');
            $variables = is_file($variablesFile)
                ? json_decode((string) file_get_contents($variablesFile), true)
                : [];
            _stattic_preview_guard_side_effects($versionId, is_array($variables) ? $variables : []);
        }
    }
    if (is_array($preview)) {
        _stattic_spacepress_preview_bind_wordpress($preview);
    }
    // A legacy-prefix Space has no core cron: its jobs run from the box worker.
    if (!$initializing && !$legacyPrefix && function_exists('add_filter')) {
        _stattic_spacepress_cron_install();
    }
    // Start the SpacePress document isolation and HTML injection streams at
    // `plugins_loaded` (priority PHP_INT_MAX - 1), immediately before
    // `SpacePress\Render\Prebuilt::serve()` runs at `PHP_INT_MAX`. That covers
    // prebuilt HTML files on both direct and document-root-reentry boots while
    // keeping verified prerender loopbacks un-injected.
    if (!$initializing && function_exists('add_action') && array_key_exists('html_insert_payload', $context)) {
        add_action('plugins_loaded', '_stattic_spacepress_stream_begin', PHP_INT_MAX - 1);
    }
}

/** Resolve the SpacePress loader class loaded from the runtime store. */
function _stattic_spacepress_loader_class(): string
{
    if (class_exists('\SpacePress\Loader\Loader', false)) {
        return '\SpacePress\Loader\Loader';
    }
    if (class_exists('\TypedPress\Loader\Loader', false)) {
        return '\TypedPress\Loader\Loader';
    }
    throw new RuntimeException('SpacePress runtime loader class is missing.');
}

function _stattic_spacepress_host_contract_supported(?array $manifest): bool
{
    return in_array($manifest['hostContract'] ?? null, [1, 2], true);
}

/** Mount the selected SpacePress build inside WordPress. */
function _stattic_spacepress_mount(?string $root = null, ?array $manifest = null): void
{
    $root ??= is_string($GLOBALS['SPACEFAST_SPACEPRESS_ROOT'] ?? null)
        ? $GLOBALS['SPACEFAST_SPACEPRESS_ROOT']
        : '';
    if ($root === '') {
        return;
    }
    $manifest ??= _stattic_spacepress_manifest($root);
    // A preview loads the build it seeded (spacepress-preview.php).
    $preview = $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'] ?? null;
    if (is_array($preview)) {
        $manifest = $preview['manifest'];
    }
    if ($manifest === null) {
        throw new RuntimeException('Invalid SpacePress manifest.');
    }
    require_once __DIR__ . '/storage.php';
    if (!_stattic_spacepress_host_contract_supported($manifest)) {
        throw new RuntimeException('Unsupported SpacePress host contract.');
    }
    foreach (['build', 'runtimeRevision', 'appHash'] as $key) {
        if (!is_string($manifest[$key] ?? null) || preg_match('/\A[0-9a-f]{64}\z/D', $manifest[$key]) !== 1) {
            throw new RuntimeException('Invalid SpacePress build reference.');
        }
    }
    global $wp_version;
    if (is_string($manifest['wordpress'] ?? null) && $manifest['wordpress'] !== '') {
        if (!is_string($wp_version) || version_compare($wp_version, $manifest['wordpress'], '<')) {
            throw new RuntimeException('This SpacePress build requires WordPress ' . $manifest['wordpress'] . '.');
        }
    }
    $privateRoot = (string) ($GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'] ?? '');
    _stattic_spacepress_define_host_constants($privateRoot);

    $runtimeDir = $root . '/store/runtime/' . $manifest['runtimeRevision'];
    $loaderFile = is_file($runtimeDir . '/spacepress-loader.php')
        ? $runtimeDir . '/spacepress-loader.php'
        : $runtimeDir . '/typedpress-loader.php';
    if (!is_file($loaderFile)) {
        throw new RuntimeException('SpacePress runtime loader is missing.');
    }
    require_once $loaderFile;

    // A preview loads its own store and its own variable set, never production's.
    // A production initialize runs with the set it was sent, staged until it succeeds.
    $initializing = ($GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT']['initializing'] ?? false) === true;
    $file = $root . (is_array($preview)
        ? '/variables-preview.json'
        : ($initializing && is_file($root . '/variables.staging.json') ? '/variables.staging.json' : '/variables.json'));
    if (is_array($preview) && !is_file($file)) {
        throw new RuntimeException('This SpacePress version has no preview variables.');
    }
    $variables = is_file($file)
        ? json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)
        : [];
    if (!is_array($variables)) {
        throw new RuntimeException('Invalid SpacePress variables.');
    }
    $variables += _stattic_spacepress_mail_variables();

    $loaderClass = _stattic_spacepress_loader_class();
    $loadOptions = _stattic_spacepress_is_legacy_typedpress($manifest)
        ? [
            'variables' => $variables,
            'url' => '/__tp/assets',
        ]
        : [
            'variables' => $variables,
            'url' => SP_ASSETS_URL,
            'assetsDir' => SP_ASSETS_DIR,
            'apiNamespace' => SP_API_NAMESPACE,
            'identityApiNamespace' => SP_IDENTITY_API_NAMESPACE,
            'apiPrefix' => SP_API_PREFIX,
            'authPrefix' => SP_AUTH_PREFIX,
        ];
    // Seed writes queue no webhooks or mail. Production seeds behave as before.
    $loadOptions['preview'] = is_array($preview);
    $loaderClass::load(is_array($preview) ? $preview['store'] : $root . '/store', $manifest['build'], $loadOptions);
    if (isset($GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_SEED'])) {
        // Both a fresh seed and a receipt-backed recovery finish readiness
        // checks after WordPress, its plugins and the app have loaded.
        add_action('wp_loaded', '_stattic_spacepress_preview_seed', PHP_INT_MIN);
    }
}

/** Read the Space overlay for the active SpacePress request. */
function _stattic_spacepress_overlay(): ?array
{
    require_once __DIR__ . '/storage.php';
    require_once __DIR__ . '/artifacts.php';
    $privateRoot = (string) ($GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'] ?? '');
    $spaceId = (string) ($GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] ?? '');
    if ($privateRoot === '' || !_stattic_id_valid($spaceId)) {
        return null;
    }
    $pointer = _stattic_runtime_read_json($privateRoot . '/spaces/' . $spaceId . '/space.json');
    $overlay = is_array($pointer) ? _stattic_v4_overlay($privateRoot, $spaceId, $pointer) : null;
    return is_array($overlay) ? $overlay : null;
}

/** Host-owned mail variables for SpacePress: the Space's authorized sender domain. */
function _stattic_spacepress_mail_variables(): array
{
    $domain = _stattic_spacepress_overlay()['email']['senderDomain'] ?? null;
    if (!is_string($domain) || $domain === '') {
        return [];
    }
    $normalized = strtolower(trim($domain));
    return [
        'SP_MAIL_SENDER_DOMAIN' => $normalized,
        'TP_MAIL_SENDER_DOMAIN' => $normalized,
    ];
}

/** A preview holds SpacePress mail (shared/preview.php); live sends it. */
function _stattic_spacepress_mail_transport(array $message): bool
{
    require_once __DIR__ . '/preview.php';
    return _stattic_preview_mail_held() || _stattic_spacepress_mail_send($message);
}

/**
 * An app's `sp/wp-hooks/wp_mail` handler may reword a message, never re-address
 * it: recipients, headers (From, Cc, Bcc) and attached or embedded files stay
 * what the caller of `wp_mail()` chose. The compiler bounds hook priorities
 * well inside PHP_INT_MIN..PHP_INT_MAX and catalogs no `pre_wp_mail`, so these
 * filters bracket every app handler. The bind registers them before the app
 * mounts, which also orders them first at an equal priority.
 */
function _stattic_spacepress_guard_wp_mail(): void
{
    // Each live `wp_mail()` call keeps its own arguments, keyed by how deeply it
    // is nested. A nested send that an exception unwound before `pre_wp_mail`
    // leaves its entry behind; the depth never matches a live outer call, and
    // the next call at that depth or shallower drops it.
    $calls = [];
    $depth = static function (): int {
        $depth = 0;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ($frame['function'] === 'wp_mail' && !isset($frame['class'])) {
                $depth++;
            }
        }
        return $depth;
    };
    $forget = static function (int $from) use (&$calls): void {
        foreach (array_keys($calls) as $depth) {
            if ($depth >= $from) {
                unset($calls[$depth]);
            }
        }
    };
    add_filter('wp_mail', static function (mixed $atts) use (&$calls, $depth, $forget): mixed {
        $current = $depth();
        $forget($current);
        $calls[$current] = $atts;
        return $atts;
    }, PHP_INT_MIN);
    add_filter('wp_mail', static function (mixed $atts) use (&$calls, $depth): mixed {
        $given = $calls[$depth()] ?? null;
        if (!is_array($given)) {
            return $atts;
        }
        foreach (['subject', 'message'] as $key) {
            if (is_array($atts) && is_string($atts[$key] ?? null)) {
                $given[$key] = $atts[$key];
            }
        }
        return $given;
    }, PHP_INT_MAX);
    // `wp_mail()` asks `pre_wp_mail` right after its `wp_mail` filter: refuse
    // a send whose envelope still changed, whatever priority changed it.
    add_filter('pre_wp_mail', static function (mixed $short, mixed $atts) use (&$calls, $depth, $forget): mixed {
        $current = $depth();
        $given = $calls[$current] ?? null;
        $forget($current);
        $envelope = static fn (mixed $value): mixed => is_array($value)
            ? array_diff_key($value, ['subject' => true, 'message' => true])
            : $value;
        if ($short !== null || $envelope($atts) === $envelope($given)) {
            return $short;
        }
        _stattic_spacepress_log('warn', 'wp_mail refused: a wp_mail filter changed its recipients, headers or files.');
        return false;
    }, PHP_INT_MAX, 2);
}

/**
 * Send a SpacePress mail message in-process through `wp_mail()`, enforcing the
 * Space's authorized sender domain, daily recipient allowance, and box send
 * slots without spawning `service-broker` or booting WordPress a second time.
 */
function _stattic_spacepress_mail_send(array $message): bool
{
    require_once __DIR__ . '/space-mail.php';
    if (_stattic_space_mail_active()) {
        throw new RuntimeException('Space mail refused: reentrant_send');
    }
    $overlay = _stattic_spacepress_overlay();
    if ($overlay === null) {
        throw new RuntimeException('Space mail routing is unavailable.');
    }
    $senderDomain = is_string($overlay['email']['senderDomain'] ?? null)
        ? strtolower(trim($overlay['email']['senderDomain']))
        : '';
    $limit = (int) ($overlay['billing']['emailRecipientsDaily'] ?? 0);
    if ($senderDomain === '' || $limit <= 0) {
        throw new RuntimeException('Space mail refused: service_not_configured');
    }
    $from = is_string($message['from']['email'] ?? null) ? trim($message['from']['email']) : '';
    if (!_stattic_space_mail_sender_matches($from, $senderDomain)) {
        throw new RuntimeException('Space mail refused: email_sender_unverified');
    }
    $mail = _stattic_space_mail_arguments($message);
    if ($mail === null) {
        throw new RuntimeException('Space mail refused: invalid_payload');
    }
    $privateRoot = (string) ($GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'] ?? '');
    if ($privateRoot === '' && function_exists('_stattic_access_private_root')) {
        $privateRoot = _stattic_access_private_root();
    }
    if ($privateRoot !== '' && _stattic_access_private_root() === '') {
        _stattic_access_private_root($privateRoot);
    }
    $spaceId = (string) ($GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] ?? '');
    if ($privateRoot === '' || !_stattic_id_valid($spaceId) || !function_exists('wp_mail')) {
        throw new RuntimeException('Space mail refused: service_not_configured');
    }
    try {
        $outcome = _stattic_space_mail_with_slot(
            $privateRoot,
            static fn (): bool => _stattic_space_mail_deliver($mail, $privateRoot, $spaceId, $senderDomain, $limit),
        );
    } catch (StatticRuntimePrivateStorageUnavailable) {
        throw new RuntimeException('Space mail refused: service_upstream_unavailable');
    }
    if ($outcome['busy']) {
        throw new RuntimeException('Space mail refused: service_upstream_unavailable');
    }
    return $outcome['accepted'];
}

/**
 * Resolve the current viewer subject for SpacePress connector calls.
 *
 * Prefers an authenticated WordPress user's Spacefast subject, then Space
 * Users / access cookie identity; returns null when anonymous.
 *
 * The app shares the `options` table, so a stored app subject is taken only in
 * the Space Users form (`usr_` + 64 hex), never as a platform principal
 * (`account:`, `person:`, `external:`): those come from the verified session
 * alone. Anything else falls back to the app-scoped `wp:<space>:<id>` subject.
 *
 * @return array{subject: string, email?: string}|null
 */
function _stattic_spacepress_connector_viewer(array $serving, string $host, string $spaceId): ?array
{
    if (function_exists('spacefast_space_users_auth')) {
        $auth = spacefast_space_users_auth();
        if (is_array($auth) && is_string($auth['userId'] ?? null) && $auth['userId'] !== '') {
            return ['subject' => $auth['userId']];
        }
    }
    if (function_exists('wp_get_current_user')) {
        $user = wp_get_current_user();
        if (is_object($user) && isset($user->ID) && (int) $user->ID > 0) {
            $userId = (int) $user->ID;
            $storedSubject = function_exists('get_option')
                ? get_option('spacefast_app_subject_' . $userId . '_' . $spaceId, '')
                : '';
            $subject = is_string($storedSubject) && preg_match('/\Ausr_[a-f0-9]{64}\z/', $storedSubject) === 1
                ? $storedSubject
                : 'wp:' . $spaceId . ':' . $userId;
            $viewer = ['subject' => $subject];
            if (is_string($user->user_email ?? null) && $user->user_email !== '') {
                $viewer['email'] = $user->user_email;
            }
            return $viewer;
        }
    }
    if ($serving !== [] && $host !== '' && function_exists('_stattic_connectors_visitor')) {
        return _stattic_connectors_visitor($serving, $host);
    }
    return null;
}

/**
 * `sp_connectors_call` filter callback: bridges SpacePress server actions to
 * Spacefast's control-plane connector relay with viewer subject + signed Space
 * runtime credential.
 *
 * Supports both positional `(null, $role, $tool, $args, $call)` and structured
 * `(null, ['role' => ..., 'tool' => ..., 'args' => ..., 'handler' => ...])`
 * invocations.
 *
 * A queued call (`$call['mode'] === 'queued'`, from `connectors.enqueue()`)
 * runs in SpacePress's connector job and may repeat: its `jobId` is the relay's
 * request id, so a repeat replays the same run, and an answer that is not
 * final yet returns a `WP_Error`, which SpacePress retries with backoff.
 *
 * @param array<string, mixed>|string $roleOrRequest
 * @param array<string, mixed> $args
 * @param array<string, mixed> $call
 */
function _stattic_spacepress_connectors_call(
    mixed $result,
    string|array $roleOrRequest,
    ?string $tool = null,
    array $args = [],
    array $call = []
): mixed {
    if ($result !== null) {
        return $result;
    }

    if (is_array($roleOrRequest)) {
        $role = is_string($roleOrRequest['role'] ?? null) ? trim($roleOrRequest['role']) : '';
        $toolName = is_string($roleOrRequest['tool'] ?? null) ? trim($roleOrRequest['tool']) : '';
        $callArgs = is_array($roleOrRequest['args'] ?? null) ? $roleOrRequest['args'] : [];
        $handler = is_array($roleOrRequest['handler'] ?? null) ? $roleOrRequest['handler'] : [];
        $requestId = is_string($roleOrRequest['requestId'] ?? null) ? trim($roleOrRequest['requestId']) : '';
    } else {
        $role = trim($roleOrRequest);
        $toolName = is_string($tool) ? trim($tool) : '';
        $callArgs = $args;
        $handler = [];
        $requestId = '';
    }
    $queued = ($call['mode'] ?? null) === 'queued';
    if ($queued && $requestId === '' && is_scalar($call['jobId'] ?? null) && (string) $call['jobId'] !== '') {
        $requestId = 'spacepress-job:' . $call['jobId'];
    }

    $context = is_array($GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT'] ?? null)
        ? $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT']
        : [];
    $answer = _stattic_spacepress_connectors_relay($context, $role, $toolName, $callArgs, $handler, $requestId);
    _stattic_spacepress_connectors_log_failure($answer, (string) ($context['version_id'] ?? ''), $role, $toolName, $handler, $requestId);
    if ($queued && in_array($answer['state'] ?? null, ['unavailable', 'approval_pending', 'running'], true) && class_exists('WP_Error')) {
        return new WP_Error('spacefast_connector_' . $answer['state'], (string) ($answer['message'] ?? ''));
    }
    return $answer;
}

/**
 * The app's own output, as SpacePress hands it over: `console.*` in a handler,
 * and a throwable it answered with a 5xx. `do_action('sp_log', $level,
 * $message, $context)` lands here, and the record goes out as one `sf-log/1`
 * line in the Space's runtime log, under this request's version.
 *
 * `$context` keys the record already has (`requestId`, `handlerName`) fill
 * those fields; everything else rides in metadata. A SpacePress line is the
 * box's: a new `source` value would make released readers, which parse it
 * strictly, drop the line, so where it came from is the writer's `box` stamp
 * (`job` under WP-Cron) and the record's own fields.
 *
 * @param array<string, mixed>|mixed $context
 */
function _stattic_spacepress_log(mixed $level, mixed $message = '', mixed $context = []): void
{
    $spacepress = is_array($GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT'] ?? null)
        ? $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT']
        : [];
    _stattic_spacepress_log_write($level, $message, $context, (string) ($spacepress['version_id'] ?? ''), 'box');
}

/**
 * The one SpacePress runtime-log writer, for the app's lines and for the
 * connector lines the runtime writes about them.
 *
 * @param array<string, mixed>|mixed $context
 */
function _stattic_spacepress_log_write(mixed $level, mixed $message, mixed $context, string $versionId, string $source): void
{
    $metadata = is_array($context) ? $context : [];
    $requestId = $metadata['requestId'] ?? null;
    $handlerName = $metadata['handlerName'] ?? null;
    unset($metadata['requestId'], $metadata['handlerName']);
    require_once __DIR__ . '/runtime-log.php';
    _stattic_runtime_log_write([
        'level' => $level,
        'requestId' => $requestId,
        'handlerName' => $handlerName,
        'message' => $message,
        'metadata' => $metadata,
    ], $versionId, $source);
}

/**
 * One `warn` runtime line per connector call that did not answer, so the author
 * sees why a page fell back without opening the dashboard. It names the role,
 * the tool, and the failure code, never the arguments or the visitor. A call
 * still waiting on approval or a run has not failed, and a visitor who has not
 * connected their own account yet is the expected first answer of a
 * per-viewer role, not something the author can fix.
 *
 * @param array<string, mixed> $answer
 * @param array<string, mixed> $handler
 */
function _stattic_spacepress_connectors_log_failure(
    array $answer,
    string $versionId,
    string $role,
    string $toolName,
    array $handler,
    string $requestId
): void {
    $state = is_string($answer['state'] ?? null) ? $answer['state'] : 'unavailable';
    if (($answer['ok'] ?? false) === true || in_array($state, ['approval_pending', 'running', 'connect_required'], true)) {
        return;
    }
    $code = is_string($answer['code'] ?? null) ? $answer['code'] : $state;
    $call = $role !== '' && $toolName !== '' ? $role . '.' . $toolName : 'call';
    $metadata = ['code' => $code, 'state' => $state];
    if (is_int($answer['status'] ?? null)) {
        $metadata['status'] = $answer['status'];
    }
    $context = $metadata + [
        'requestId' => $requestId,
        'handlerName' => is_string($handler['name'] ?? null) ? $handler['name'] : null,
    ];
    _stattic_spacepress_log_write('warn', "Connector {$call} failed: {$code}.", $context, $versionId, 'connector');
}

/**
 * The relay call itself: every early refusal and every answer the control plane
 * gives comes back as one result shape.
 *
 * @param array<string, mixed> $context
 * @param array<string, mixed> $callArgs
 * @param array<string, mixed> $handler
 * @return array<string, mixed>
 */
function _stattic_spacepress_connectors_relay(
    array $context,
    string $role,
    string $toolName,
    array $callArgs,
    array $handler,
    string $requestId
): array {
    if ($role === '' || $toolName === '') {
        return [
            'ok' => false,
            'state' => 'invalid_request',
            'code' => 'connector_call_invalid',
            'message' => 'Connector role and tool name are required.',
        ];
    }

    $privateRoot = (string) ($context['private_root'] ?? ($GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'] ?? ''));
    $spaceId = (string) ($context['space_id'] ?? ($GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] ?? ''));
    $versionId = (string) ($context['version_id'] ?? '');
    $versionRoot = (string) ($context['version_root'] ?? ($privateRoot !== '' && $spaceId !== '' && $versionId !== ''
        ? _stattic_version_root($privateRoot, $spaceId, $versionId)
        : ''));
    $serving = is_array($context['serving'] ?? null) && $context['serving'] !== []
        ? $context['serving']
        : (is_array($GLOBALS['SPACEFAST_PAGE_SERVING'] ?? null) ? $GLOBALS['SPACEFAST_PAGE_SERVING'] : []);
    if ($spaceId !== '' && !isset($serving['space_id'])) {
        $serving['space_id'] = $spaceId;
    }
    if ($versionId !== '' && !isset($serving['version_id'])) {
        $serving['version_id'] = $versionId;
    }
    if ($privateRoot !== '' && _stattic_access_private_root() === '') {
        _stattic_access_private_root($privateRoot);
    }

    require_once __DIR__ . '/../runtime/connectors.php';
    $token = $versionRoot !== '' ? _stattic_connectors_token($versionRoot) : '';
    $apiUrl = rtrim(_stattic_config_value('SPACEFAST_API_BASE_URL'), '/');
    if (!_stattic_platform_destination_allowed($apiUrl)) {
        return [
            'ok' => false,
            'state' => 'unavailable',
            'code' => 'connectors_unavailable',
            'message' => 'Connections are unavailable. Try again.',
        ];
    }
    $hasSpaceIdentity = $spaceId !== '' && $versionId !== '' && is_file($privateRoot . '/runtime/space-identity-key.json');
    if ($token === '' && !$hasSpaceIdentity) {
        return [
            'ok' => false,
            'state' => 'unbound',
            'code' => 'connector_role_unknown',
            'message' => 'This Space has no connector credential configured.',
        ];
    }

    $host = _stattic_normalize_host_authority((string) ($_SERVER['HTTP_HOST'] ?? ''));
    // The viewer is always this request's own; app code never names one.
    $visitor = _stattic_spacepress_connector_viewer($serving, $host, $spaceId);

    $handlerName = is_string($handler['name'] ?? null) && $handler['name'] !== '' ? $handler['name'] : 'spacepress';
    $handlerMode = ($handler['mode'] ?? null) === 'read' ? 'read' : 'write';
    $callIndex = is_int($handler['callIndex'] ?? null) && $handler['callIndex'] >= 0 ? $handler['callIndex'] : 0;

    $call = [
        'surface' => 'zero',
        'role' => $role,
        'tool' => $toolName,
        'args' => (object) $callArgs,
        'visitor' => $visitor,
        'handler' => [
            'name' => $handlerName,
            'mode' => $handlerMode,
            'callIndex' => $callIndex,
        ],
        'acceptsSharedReads' => true,
    ];
    if ($requestId !== '' && strlen($requestId) <= 255 && preg_match('/[\x00-\x1F\x7F]/', $requestId) !== 1) {
        $call['requestId'] = $requestId;
    }

    $response = _stattic_connectors_post(
        $apiUrl . '/v1/runtime/connectors/calls',
        $token,
        $call,
        STATTIC_CONNECTORS_CALL_TIMEOUT_SECONDS,
        $serving
    );
    $answer = json_decode($response['body'], true);
    if ($response['error'] !== null || !is_array($answer) || $response['status'] === 401 || $response['status'] >= 500) {
        return [
            'ok' => false,
            'state' => 'unavailable',
            'code' => 'connectors_unavailable',
            'status' => (int) ($response['status'] ?? 502),
            'message' => 'Connections are unavailable. Try again.',
        ];
    }
    if ($response['status'] >= 400) {
        return [
            'ok' => false,
            'state' => 'error',
            'code' => is_string($answer['code'] ?? null) ? $answer['code'] : 'connectors_unavailable',
            'status' => (int) $response['status'],
            'message' => is_string($answer['detail'] ?? null) ? $answer['detail'] : '',
        ];
    }

    $state = is_array($answer['state'] ?? null) ? $answer['state'] : [];
    $code = is_string($state['code'] ?? null) ? $state['code'] : '';
    if ($code === 'ok') {
        $rawResult = $answer['result'] ?? ($answer['run']['result'] ?? null);
        $out = ['ok' => true, 'state' => 'ok', 'data' => $rawResult];
        if (is_array($rawResult) && ($rawResult['ok'] ?? null) === true && array_key_exists('data', $rawResult)) {
            $out['data'] = $rawResult['data'];
            if (is_array($rawResult['http'] ?? null)) {
                $out['http'] = $rawResult['http'];
            }
        }
        if (is_string($state['cachedAt'] ?? null)) {
            $out['cachedAt'] = $state['cachedAt'];
        }
        return $out;
    }

    if ($code === 'approval_pending' && ($state['pendingReason'] ?? null) === 'running') {
        $code = 'running';
    }
    $out = [
        'ok' => false,
        'state' => $code !== '' ? $code : 'unavailable',
        'message' => (string) ($state['message'] ?? ''),
    ];
    foreach (['connectUrl', 'approvalUrl'] as $link) {
        if (is_string($state[$link] ?? null) && $state[$link] !== '') {
            $out[$link] = $state[$link];
        }
    }
    return $out;
}

/** Whether two variable sets hold the same names and the same exact values, in any order. */
function _stattic_spacepress_same_variables(array $a, array $b): bool
{
    ksort($a, SORT_STRING);
    ksort($b, SORT_STRING);
    return $a === $b;
}

/** @return array<string, string> */
function _stattic_spacepress_valid_variables(mixed $set): array
{
    if (!is_array($set)) {
        throw new RuntimeException('Invalid SpacePress variables.');
    }
    foreach ($set as $name => $value) {
        if (!is_string($name) || !is_string($value)) {
            throw new RuntimeException('Invalid SpacePress variables.');
        }
    }
    return $set;
}

function _stattic_spacepress_variable_digests(array $values): object
{
    return (object) array_map(static fn (string $value): string => hash('sha256', $value), _stattic_spacepress_valid_variables($values));
}

/**
 * Write private SpacePress runtime variables at finalize. `variables.json` is
 * the production binding's set; `variables-preview.json`, resolved without the
 * production target, is the preview binding's.
 */
function _stattic_spacepress_write_variables(string $privateRoot, string $spaceId, string $versionId, mixed $variables, mixed $previewVariables = null): void
{
    $versionRoot = $privateRoot . '/spaces/' . $spaceId . '/versions/' . $versionId;
    $root = _stattic_spacepress_version_root($versionRoot);
    if ($root === null) {
        return;
    }
    _stattic_runtime_write_json_atomic($root . '/variables.json', _stattic_spacepress_valid_variables($variables), true);
    if ($previewVariables !== null) {
        _stattic_runtime_write_json_atomic($root . '/variables-preview.json', _stattic_spacepress_valid_variables($previewVariables), true);
    }
}

/**
 * One version's production lifecycle as read from disk now
 * (spacepress-lifecycle-machine.php, machine B). `$compiledRoot` is its
 * `.spacepress-compiled`; the Space's root is three levels up.
 */
function _stattic_spacepress_version_state(string $compiledRoot, string $versionId): array
{
    require_once __DIR__ . '/storage.php';
    require_once __DIR__ . '/preview.php';
    clearstatcache();
    $spaceRoot = dirname($compiledRoot, 3);
    $read = static fn (string $path): ?array => is_file($path) && is_array($value = _stattic_runtime_read_json($path)) ? $value : null;
    $liveVersionId = _stattic_runtime_live_version_id(dirname($spaceRoot, 2), basename($spaceRoot));
    return _sf_sp_version_read_state([
        'version_id' => $versionId,
        'lifecycle' => $read($compiledRoot . '/lifecycle.json'),
        'finalized' => $read($compiledRoot . '/finalized.json'),
        'ready' => $read($compiledRoot . '/ready.json'),
        'live_version_id' => $liveVersionId,
        'current_version_id' => _stattic_spacepress_current_version(dirname($spaceRoot, 2), basename($spaceRoot)),
    ]);
}

/**
 * Store a version's lifecycle, with the marker an older engine reads for it:
 * `finalized.json` names the baseline its migrations were compiled against.
 * Callers hold the Space's finalize lock.
 */
function _stattic_spacepress_version_store(string $compiledRoot, array $state, bool $throwOnFailure = false): void
{
    _stattic_runtime_write_json_atomic($compiledRoot . '/finalized.json', [
        'version_id' => $state['version_id'],
        'baseline_version_id' => $state['baseline_version_id'],
    ], $throwOnFailure);
    _stattic_runtime_write_json_atomic($compiledRoot . '/lifecycle.json', $state, $throwOnFailure);
}

final class SpacePressInitializationCommitException extends RuntimeException {}

final class SpacePressInitializationNeedsRepair extends RuntimeException
{
    public const PROBLEM_CODE = 'spacepress_initialize_needs_repair';
}

/** Called under the finalize lock after a loader may have changed WordPress. */
function _stattic_spacepress_require_initialization_receipt(string $compiledRoot, ?Throwable $cause = null): never
{
    $build = _stattic_spacepress_manifest($compiledRoot)['build'] ?? null;
    if (is_file($compiledRoot . '/variables.staging.json')
        && is_string($build) && preg_match('/\A[0-9a-f]{64}\z/D', $build) === 1
        && _sf_path_verifiably_absent($compiledRoot . '/store/ready/' . $build . '.json')) {
        throw new SpacePressInitializationNeedsRepair(
            'SpacePress initialization stopped without a completion receipt. Contact support to verify the WordPress database before recovering this version.',
            0,
            $cause,
        );
    }
    throw new SpacePressInitializationCommitException('The SpacePress initialization receipt is unavailable.', 0, $cause);
}

/** These inputs were reserved under the finalize lock before entering WordPress. */
function _stattic_spacepress_initialization_pending(string $compiledRoot): bool
{
    return !_sf_path_verifiably_absent($compiledRoot . '/variables.staging.json');
}

/** The production loader completed this build under the Space's finalize lock. */
function _stattic_spacepress_initialization_receipt(string $compiledRoot): bool
{
    $build = _stattic_spacepress_manifest($compiledRoot)['build'] ?? null;
    return is_string($build) && preg_match('/\A[0-9a-f]{64}\z/D', $build) === 1
        && is_file($compiledRoot . '/store/ready/' . $build . '.json');
}

/**
 * Initialize a finalized SpacePress version against the Space's WordPress: run
 * its migrations, install and seed. `$values` is the production variable set
 * to run it with (null keeps the set it finalized with). The set is staged
 * beside the version and becomes its `variables.json` only once the
 * loader completes. If it may have changed WordPress, preserve the staged
 * inputs until its completion receipt is available.
 *
 * Callers hold the Space's finalize lock. Throws when the initialize fails.
 */
function _stattic_spacepress_initialize(
    string $privateRoot,
    string $spaceId,
    string $versionId,
    array $authority = [],
    ?array $values = null,
    ?callable $beforeReady = null,
): void
{
    if (!isset($authority['legacy_prefix'])) {
        if (
            ($authority['activate']['config']['legacy_prefix'] ?? false) === true
            || in_array($authority['zero_generation'] ?? null, ['v2', 'tp_v1'], true)
        ) {
            $authority['legacy_prefix'] = true;
        } else {
            require_once __DIR__ . '/storage.php';
            require_once __DIR__ . '/artifacts.php';
            $pointer = _stattic_runtime_read_json($privateRoot . '/spaces/' . $spaceId . '/space.json');
            $overlay = is_array($pointer) ? _stattic_v4_overlay($privateRoot, $spaceId, $pointer) : null;
            if (
                is_array($overlay)
                && (
                    ($overlay['legacy_prefix'] ?? false) === true
                    || in_array($overlay['zero_generation'] ?? null, ['v2', 'tp_v1'], true)
                )
            ) {
                $authority['legacy_prefix'] = true;
            }
        }
    }
    $compiled = _stattic_spacepress_version_root(_stattic_version_root($privateRoot, $spaceId, $versionId));
    if ($compiled === null) {
        return;
    }
    $state = _stattic_spacepress_version_state($compiled, $versionId);
    if (_sf_sp_version_initialized($state)) {
        return;
    }
    $step = _sf_sp_version_transition($state, ['type' => 'initialize', 'checks_live' => false]);
    if ($step['decision'] !== 'initialize') {
        throw new RuntimeException('This SpacePress version has not finalized.');
    }
    $state = $step['state'];
    $staged = $compiled . '/variables.staging.json';
    $ran = _stattic_spacepress_initialization_receipt($compiled);
    if ($ran) {
        $build = _stattic_spacepress_manifest($compiled)['build'];
        $receipt = _stattic_runtime_read_json($compiled . '/store/ready/' . $build . '.json');
        if (($receipt['build'] ?? null) !== $build) {
            throw new SpacePressInitializationCommitException('The SpacePress initialization receipt is unavailable.');
        }
    } else {
        // A killed loader can have committed migrations and seed records before
        // publishing its receipt. Only the matching receipt can settle that attempt.
        if (_stattic_spacepress_initialization_pending($compiled)) {
            _stattic_spacepress_require_initialization_receipt($compiled);
        }
        $inputs = $values ?? _stattic_runtime_read_json_strict($compiled . '/variables.json') ?? [];
        _stattic_spacepress_version_store($compiled, $state, true);
        _stattic_runtime_write_json_atomic($staged, _stattic_spacepress_valid_variables($inputs), true);
        $loaderStarted = false;
        try {
            if (!_stattic_spacepress_select($privateRoot, $spaceId, $versionId, $authority, true)) {
                throw new RuntimeException('The finalized SpacePress version is unavailable.');
            }
            $root = (string) $GLOBALS['SPACEFAST_SPACEPRESS_ROOT'];
            if (function_exists('did_action') && did_action('plugins_loaded') > 0) {
                throw new RuntimeException('WordPress booted before the candidate SpacePress version was selected.');
            }
            $bootstrap = dirname($privateRoot, 2) . '/wp-load.php';
            if (!is_file($bootstrap)) {
                throw new RuntimeException('WordPress is required for SpacePress.');
            }
            (static function (string $file): void {
                require_once $file;
            })($bootstrap);
            $manifest = _stattic_spacepress_manifest($root);
            if ($manifest === null) {
                throw new RuntimeException('SpacePress manifest is missing.');
            }
            $loaderClass = _stattic_spacepress_loader_class();
            $loaderStarted = true;
            $loaderClass::initialize($root . '/store', $manifest['build']);
        } catch (Throwable $failure) {
            if (_stattic_spacepress_initialization_receipt($compiled)) {
                throw new SpacePressInitializationCommitException('SpacePress initialization needs to finish recording its result.', 0, $failure);
            }
            if ($loaderStarted) {
                _stattic_spacepress_require_initialization_receipt($compiled, $failure);
            }
            @unlink($staged);
            _stattic_spacepress_version_store($compiled, _sf_sp_version_transition($state, ['type' => 'initialize_failed', 'error' => $failure->getMessage()])['state']);
            throw $failure;
        }
    }
    // A receipt makes the staged set authoritative. Commit that set without
    // booting WordPress or using the values supplied by the new request.
    try {
        // Direct finalize has post-compile artifacts to finish while the
        // WordPress receipt can still drive recovery without an upload.
        if ($beforeReady !== null) $beforeReady();
        if (is_file($staged) && !@rename($staged, $compiled . '/variables.json')) {
            throw new RuntimeException('Cannot record the SpacePress production variables.');
        }
        $current = _stattic_spacepress_current_version($privateRoot, $spaceId);
        if (!$ran || $current === $state['baseline_version_id'] || $current === $versionId) {
            _stattic_runtime_write_json_atomic($privateRoot . '/spaces/' . $spaceId . '/spacepress-current.json', ['version_id' => $versionId], true);
        }
        _stattic_spacepress_version_store($compiled, _sf_sp_version_transition($state, ['type' => 'initialized'])['state'], true);
        _stattic_runtime_write_json_atomic($compiled . '/ready.json', ['version_id' => $versionId], true);
    } catch (Throwable $failure) {
        throw new SpacePressInitializationCommitException('SpacePress initialization needs to finish recording its result.', 0, $failure);
    }
}

/**
 * The version last initialized on the Space's WordPress: the next finalize's
 * migration baseline. SpacePress records it in `spacepress-current.json`; a
 * Space that ran Zero v2 or TypedPress before the rename has only
 * `zero-v2-current.json` until its next initialize.
 */
function _stattic_spacepress_current_version(string $privateRoot, string $spaceId): ?string
{
    require_once __DIR__ . '/storage.php';
    foreach (['spacepress-current.json', 'zero-v2-current.json'] as $name) {
        $current = _stattic_runtime_read_json($privateRoot . '/spaces/' . $spaceId . '/' . $name);
        if (is_array($current)) {
            return is_string($current['version_id'] ?? null) ? $current['version_id'] : null;
        }
    }
    return null;
}

/** WP-CLI bootstrap snippet for scheduled worker runs on a SpacePress version. */
function _stattic_spacepress_wp_bootstrap(
    string $privateRoot,
    string $spaceId,
    string $versionId,
    bool $initializing = false,
    bool $legacyPrefix = false
): string {
    $authority = ['zero_generation' => 'spacepress'];
    if ($legacyPrefix) {
        $authority['legacy_prefix'] = true;
    }
    return 'require_once ' . var_export(__DIR__ . '/context.php', true) . ';'
        . 'require_once ' . var_export(__DIR__ . '/storage.php', true) . ';'
        . 'require_once ' . var_export(__FILE__, true) . ';'
        . '_stattic_spacepress_select(' . var_export($privateRoot, true) . ',' . var_export($spaceId, true) . ',' . var_export($versionId, true) . ',' . var_export($authority, true) . ',' . ($initializing ? 'true' : 'false') . ');';
}

/**
 * Whether `$path` is WordPress's REST API on a SpacePress version, which no
 * Functions route may claim: the app's client calls more of `/wp-json` than
 * the app API (core's ability run route, identity), and a worker that claims
 * the whole site must not answer any of it.
 */
function _stattic_spacepress_owns_rest_path(string $versionRoot, string $path): bool
{
    return ($path === '/wp-json' || str_starts_with($path, '/wp-json/'))
        && _stattic_spacepress_version_manifest($versionRoot) !== null;
}

/**
 * Whether `$path` is claimed by this SpacePress build:
 * - `/wp-json/spacepress/v1/*`
 * - `/wp-json/spacepress-identity/v1/*`
 * - `/__spacefast/auth/*`
 * - `/wp-admin/new/*`
 * - declared `pagePaths` and `routes` from `manifest.json`
 *
 * Deliberately does NOT claim `/identity` or `/identity/*` on `spacepress.hosted.v1`:
 * browser auth flows through `wp-login.php` and `/__spacefast/auth/*`.
 * Pre-cutover `typedpress.hosted.v1` manifests retain their legacy framework paths
 * (`/identity*`, `/typedpress-admin*`, `/__tp/*`, `/wp-json/typedpress-identity/*`,
 * `/wp-json/typedpress/v1/*`) so already-deployed Spaces stay reachable.
 */
function _stattic_spacepress_path_claimed(string $path, array $manifest): bool
{
    if (
        $path === SPACEFAST_SPACEPRESS_API_PREFIX
        || str_starts_with($path, SPACEFAST_SPACEPRESS_API_PREFIX . '/')
        || $path === SPACEFAST_SPACEPRESS_IDENTITY_API_PREFIX
        || str_starts_with($path, SPACEFAST_SPACEPRESS_IDENTITY_API_PREFIX . '/')
        || $path === SPACEFAST_SPACEPRESS_AUTH_PREFIX
        || str_starts_with($path, SPACEFAST_SPACEPRESS_AUTH_PREFIX . '/')
        || $path === '/wp-admin/new'
        || str_starts_with($path, '/wp-admin/new/')
    ) {
        return true;
    }
    if (
        _stattic_spacepress_is_legacy_typedpress($manifest)
        && (
            in_array($path, ['/identity', '/typedpress-admin', '/__tp', '/wp-json/typedpress-identity', '/wp-json/typedpress/v1'], true)
            || str_starts_with($path, '/identity/')
            || str_starts_with($path, '/typedpress-admin/')
            || str_starts_with($path, '/__tp/')
            || str_starts_with($path, '/wp-json/typedpress-identity/')
            || str_starts_with($path, '/wp-json/typedpress/v1/')
        )
    ) {
        return true;
    }

    $patterns = array_merge(
        is_array($manifest['pagePaths'] ?? null) ? $manifest['pagePaths'] : [],
        is_array($manifest['routes'] ?? null) ? array_column($manifest['routes'], 'path') : []
    );
    foreach ($patterns as $pattern) {
        if (!is_string($pattern) || $pattern === '') {
            continue;
        }
        $trimmed = trim($pattern, '/');
        if ($trimmed === '') {
            if ($path === '/') {
                return true;
            }
            continue;
        }
        $segments = explode('/', $trimmed);
        $regex = implode('/', array_map(
            static fn (string $part): string => str_starts_with($part, ':')
                ? '[^/]+'
                : (str_starts_with($part, '*') ? '.*' : preg_quote($part, '~')),
            $segments
        ));
        if (preg_match('~^/' . $regex . '/?$~D', $path) === 1) {
            return true;
        }
    }
    return false;
}

/** Serve a SpacePress static asset under `SP_ASSETS_URL` (or `/__tp/assets/` for legacy TypedPress builds). */
function _stattic_spacepress_try_serve_asset(array $context, string $root, array $manifest, string $path, string $method): bool
{
    $spacepressPrefix = SPACEFAST_SPACEPRESS_ASSETS_URL . '/';
    $uploadsPrefix = SPACEFAST_SPACEPRESS_UPLOADS_ASSETS_URL . '/';
    $legacyAssetPrefix = '/__tp/assets/';
    $isLegacyAsset = _stattic_spacepress_is_legacy_typedpress($manifest)
        && str_starts_with($path, $legacyAssetPrefix);
    $isUploadsAsset = str_starts_with($path, $uploadsPrefix);
    if (!str_starts_with($path, $spacepressPrefix) && !$isUploadsAsset && !$isLegacyAsset) {
        return false;
    }
    $prefix = $isLegacyAsset ? $legacyAssetPrefix : ($isUploadsAsset ? $uploadsPrefix : $spacepressPrefix);
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        _stattic_method_not_allowed('GET, HEAD');
    }
    $relative = substr($path, strlen($prefix));
    if (str_contains($relative, "\0") || str_contains($relative, '\\') || preg_match('~(?:^|/)\.\.(?:/|$)~', $relative) === 1) {
        _stattic_problem_response(404, 'not_found', 'No such SpacePress asset.');
    }
    $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
    $types = [
        'js' => 'text/javascript',
        'mjs' => 'text/javascript',
        'css' => 'text/css',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'gif' => 'image/gif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'eot' => 'application/vnd.ms-fontobject',
    ];
    // Imported app assets (`sp/app/assets/<stem>-<hash>.<ext>`) and SpacePress
    // app `public/` files are public build assets. Other documents bundled
    // inside the runtime or a plugin are not part of the app's asset surface.
    $isAppAsset = preg_match(
        '~^app/[a-f0-9]{64}/plugins/[^/]+/(?:(?:sp|tp)/app/assets/[A-Za-z0-9_.-]+-[a-f0-9]{12,16}\.[A-Za-z0-9]+|public/.+)$~D',
        $relative
    ) === 1;
    if ($isAppAsset) {
        $types += [
            'bmp' => 'image/bmp',
            'tif' => 'image/tiff',
            'tiff' => 'image/tiff',
            'apng' => 'image/apng',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'ogv' => 'video/ogg',
            'ogg' => 'audio/ogg',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'flac' => 'audio/flac',
            'aac' => 'audio/aac',
            'm4a' => 'audio/mp4',
            'opus' => 'audio/opus',
            'mov' => 'video/quicktime',
            'pdf' => 'application/pdf',
            'wasm' => 'application/wasm',
            'txt' => 'text/plain',
            'csv' => 'text/csv',
            'xml' => 'application/xml',
            'webmanifest' => 'application/manifest+json',
            'glb' => 'model/gltf-binary',
            'gltf' => 'model/gltf+json',
            'zip' => 'application/zip',
            'vtt' => 'text/vtt',
        ];
    }
    if (!isset($types[$extension])) {
        _stattic_problem_response(404, 'not_found', 'No such SpacePress asset.');
    }

    // Only private storage: the request reached here through the access check,
    // and a public-docroot copy is exactly what that check cannot cover.
    $resolved = null;
    $servedFromStore = false;
    $assetsDir = realpath(_stattic_spacepress_assets_dir((string) $context['private_root'], (string) $context['space_id']));
    $embedded = !empty($GLOBALS['SPACEFAST_ADMIN_EMBED_SESSION']);
    if (!$embedded && is_string($assetsDir)) {
        $candidate = realpath($assetsDir . '/' . $relative);
        if (is_string($candidate) && str_starts_with($candidate, $assetsDir . '/') && is_file($candidate)) {
            $resolved = $candidate;
        }
    }
    if ($resolved === null) {
        $store = realpath($root . '/store');
        $candidate = realpath($root . '/store/' . $relative);
        // The version's build, and the one its preview seeded if promote
        // compiled the version again since: both are this version's code.
        require_once __DIR__ . '/spacepress-preview.php';
        $builds = array_filter([$manifest, _stattic_spacepress_manifest(_stattic_spacepress_preview_dir(
            (string) $context['private_root'],
            (string) $context['space_id'],
            (string) $context['version_id']
        ))]);
        $allowed = false;
        foreach ($builds as $build) {
            $appHash = is_string($build['appHash'] ?? null) ? $build['appHash'] : '';
            $runtimeRev = is_string($build['runtimeRevision'] ?? null) ? $build['runtimeRevision'] : '';
            $allowed = $allowed
                || ($appHash !== '' && str_starts_with($relative, 'app/' . $appHash . '/plugins/'))
                || ($runtimeRev !== '' && str_starts_with($relative, 'runtime/' . $runtimeRev . '/'));
        }
        if ($allowed && is_string($store) && is_string($candidate)
            && str_starts_with($candidate, $store . '/') && is_file($candidate)
            && (!$embedded || $candidate === $store . '/' . $relative)) {
            $resolved = $candidate;
            $servedFromStore = true;
        }
    }
    if ($resolved === null) {
        _stattic_problem_response(404, 'not_found', 'No such SpacePress asset.');
    }

    if (function_exists('_stattic_v4_content_type_policy_check')) {
        $policy = _stattic_v4_content_type_policy_check($context, ['content-type' => $types[$extension]]);
        if ($policy !== null) {
            _stattic_render_content_type_blocked($policy);
        }
    }
    require_once __DIR__ . '/cache-policy.php';
    $clientPath = is_string($context['client_path'] ?? null) ? $context['client_path'] : null;
    $clientMatchesAsset = empty($context['request_varying']) && ($clientPath === null || $clientPath === $path);
    $isRuntimeAsset = $servedFromStore && $clientMatchesAsset && preg_match('~^runtime/[a-f0-9]{64}/~D', $relative) === 1;
    $isAppStoreAsset = $servedFromStore && $clientMatchesAsset && preg_match('~^app/[a-f0-9]{64}/plugins/~D', $relative) === 1;
    $isPrivate = !empty($context['private_cache'])
        || empty($context['open'])
        || (function_exists('_stattic_authenticated_response') && _stattic_authenticated_response());
    if (!$isPrivate && ($isRuntimeAsset || $isAppStoreAsset)) {
        $cachePolicy = _stattic_cache_policy([
            'private' => false,
            'public' => 'public, max-age=31536000, immutable',
        ]);
        $headers = _stattic_cache_policy_header_map($cachePolicy) + [
            STATTIC_EDGE_CACHE_HEADER => _stattic_edge_cache_directive($cachePolicy['cache_control']),
            'X-Content-Type-Options' => 'nosniff',
        ];
    } elseif ($isRuntimeAsset && !_stattic_cache_policy_no_store_flags()) {
        // Content-addressed runtime bundles (`runtime/<64-hex>/...`) carry no
        // customer data. Keep them out of shared edge caches on protected
        // Spaces, while allowing the browser to cache them across opens.
        if (function_exists('_stattic_authenticated_immutable_asset')) {
            _stattic_authenticated_immutable_asset(true);
        }
        $headers = [
            'Cache-Control' => 'private, max-age=31536000, immutable',
            STATTIC_EDGE_CACHE_HEADER => SPACEFAST_EDGE_CACHE_OPT_OUT,
            'X-Content-Type-Options' => 'nosniff',
        ];
    } else {
        $headers = [
            'Cache-Control' => 'private, no-store',
            STATTIC_EDGE_CACHE_HEADER => SPACEFAST_EDGE_CACHE_OPT_OUT,
            'X-Content-Type-Options' => 'nosniff',
        ];
    }
    if ($extension === 'svg' || $extension === 'xml') {
        $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox";
    }
    _stattic_response_send(
        200,
        $method === 'HEAD' ? '' : (string) file_get_contents($resolved),
        $types[$extension],
        $headers
    );
}

/**
 * Whether a SpacePress request path may receive Spacefast HTML injection
 * (SDK tag, baked static tags, and author snippets). Excludes WordPress and
 * SpacePress REST APIs, admin screens, and reserved platform auth/control paths.
 */
function _stattic_spacepress_html_insert_path_allowed(string $path, array $manifest): bool
{
    $lower = strtolower($path);
    if (
        $lower === '/wp-json'
        || str_starts_with($lower, '/wp-json/')
        || $lower === '/wp-admin'
        || str_starts_with($lower, '/wp-admin/')
        || $lower === SPACEFAST_SPACEPRESS_AUTH_PREFIX
        || str_starts_with($lower, SPACEFAST_SPACEPRESS_AUTH_PREFIX . '/')
        // Markdown twins (`*.md`) serve `text/markdown`, never HTML; skipping
        // them here keeps browser-style requests from withholding their 304 validators.
        || str_ends_with($lower, '.md')
    ) {
        return false;
    }
    if (
        _stattic_spacepress_is_legacy_typedpress($manifest)
        && (
            $lower === '/typedpress-admin'
            || str_starts_with($lower, '/typedpress-admin/')
            || $lower === '/identity'
            || str_starts_with($lower, '/identity/')
            || $lower === '/__tp'
            || str_starts_with($lower, '/__tp/')
        )
    ) {
        return false;
    }
    return true;
}

/** Whether the current request is a verified SpacePress or legacy TypedPress prerender loopback. */
function _stattic_spacepress_is_prerendering(): bool
{
    foreach (['\SpacePress\Render\Prebuilt', '\TypedPress\Render\Prebuilt'] as $class) {
        if (class_exists($class, false) && method_exists($class, 'prerendering') && $class::prerendering()) {
            return true;
        }
    }
    return false;
}

/**
 * Start the SpacePress document isolation and HTML injection output streams
 * once per request. Idempotent: may be invoked on `plugins_loaded` (before
 * `SpacePress\Render\Prebuilt::serve()`) and again before `wp()`.
 */
function _stattic_spacepress_stream_begin(): void
{
    if (!empty($GLOBALS['SPACEFAST_SPACEPRESS_STREAM_STARTED'])) {
        return;
    }
    $GLOBALS['SPACEFAST_SPACEPRESS_STREAM_STARTED'] = true;
    if (function_exists('_stattic_document_isolation_stream_begin')) {
        _stattic_document_isolation_stream_begin();
    }
    $payload = $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT']['html_insert_payload'] ?? null;
    if (!is_array($payload) || implode('', $payload) === '') {
        return;
    }
    // Verified SpacePress/TypedPress prerender loopbacks must capture pure app
    // HTML so runtime SDK/snippets are never baked into prebuilt files on disk
    // or injected twice on serve.
    if (_stattic_spacepress_is_prerendering()) {
        return;
    }
    require_once __DIR__ . '/html-insert.php';
    // Withhold conditional validators on HTML document requests so prebuilt
    // responses never answer a stale 304 against an un-injected file's ETag.
    if (_stattic_html_insert_withholds_validators($payload)) {
        unset($_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE']);
    }
    // HEAD has no body to transform, but eligible HTML responses must still
    // drop un-injected ETag/Last-Modified/Content-Length headers so HEAD agrees
    // with the injected GET representation.
    if (_stattic_runtime_request_method() === 'HEAD') {
        $GLOBALS['SPACEFAST_HTML_INSERT_STRIP_HEAD_VALIDATORS'] = true;
        return;
    }
    _stattic_html_insert_stream_begin($payload);
}

/** Flush whichever SpacePress output streams remain open at exit. */
function _stattic_spacepress_stream_end(): void
{
    if (function_exists('_stattic_html_insert_stream_end')) {
        _stattic_html_insert_stream_end();
    }
    if (function_exists('_stattic_enforce_document_isolation')) {
        _stattic_enforce_document_isolation();
    }
    if (!empty($GLOBALS['SPACEFAST_DOCUMENT_ISOLATION_STREAM_ACTIVE'])) {
        $GLOBALS['SPACEFAST_DOCUMENT_ISOLATION_STREAM_ACTIVE'] = false;
        ob_end_flush();
    }
}

/**
 * Route SpacePress claimed paths, declared pages, and API routes.
 *
 * Returns true ONLY when the request is deferred to the document root's front
 * controller (`SPACEFAST_RUNTIME_DOCUMENT_ROOT_REENTRY`); exits when served;
 * returns false when this version is not SpacePress or does not claim `$path`.
 */
function _stattic_spacepress_try_serve(array $context, string $path, string $method): bool
{
    $versionRoot = _stattic_version_root(
        (string) $context['private_root'],
        (string) $context['space_id'],
        (string) $context['version_id']
    );
    $root = _stattic_spacepress_version_root($versionRoot);
    if ($root === null) {
        return false;
    }
    $manifest = _stattic_spacepress_manifest($root);
    if ($manifest === null) {
        return false;
    }

    _stattic_spacepress_try_serve_asset($context, $root, $manifest, $path, $method);

    // Sign in with Spacefast returns to the Space's reserved app callback
    // (wordpress/typedpress.php names it); it is SpacePress / TypedPress
    // Identity's own provider callback, for the Spacefast provider.
    if ($path === '/__spacefast/oauth/typedpress' || $path === '/__spacefast/oauth/spacepress') {
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            _stattic_method_not_allowed('GET, HEAD');
        }
        $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
        $_SERVER['QUERY_STRING'] = 'provider=spacefast' . ($query === '' ? '' : '&' . $query);
        $_GET = ['provider' => 'spacefast'] + $_GET;
        $path = _stattic_spacepress_is_legacy_typedpress($manifest)
            ? '/identity/provider/callback'
            : SPACEFAST_SPACEPRESS_AUTH_PREFIX . '/provider/callback';
    }

    if (!_stattic_spacepress_path_claimed($path, $manifest)) {
        return false;
    }

    _stattic_spacepress_select(
        (string) $context['private_root'],
        (string) $context['space_id'],
        (string) $context['version_id'],
        is_array($context['serving'] ?? null) ? $context['serving'] : []
    );
    require_once __DIR__ . '/wordpress-scope.php';

    $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
    $_SERVER['REQUEST_URI'] = $path . ($query === '' ? '' : '?' . $query);
    if (isset($_SERVER['PATH_INFO'])) {
        $_SERVER['PATH_INFO'] = $path;
    }
    // Who the visitor is and which Space role they hold, before WordPress
    // boots here or in the provider's front controller: the Spacefast plugin
    // (wordpress/typedpress.php) makes that person the app's WordPress user
    // and lends the role for this request only.
    _stattic_spacepress_resolve_visitor(
        is_array($context['serving'] ?? null) ? $context['serving'] : [],
        (string) ($context['host'] ?? ''),
        $path,
        $method,
        is_string($context['private_root'] ?? null) ? $context['private_root'] : null
    );
    // A page whose admission needed a Grant, that runs as a platform principal,
    // or that carries a draft tag-preview token is never a shared-cache copy,
    // whatever the app's render cache sets (shared/response.php applies it when
    // the headers leave PHP).
    $hasTagPreview = is_string($context['tag_preview'] ?? null) && $context['tag_preview'] !== '';
    if ((!empty($context['private_cache']) || isset($GLOBALS['SPACEFAST_CONTENT_PRINCIPAL']) || $hasTagPreview)
        && function_exists('_stattic_authenticated_response')) {
        _stattic_authenticated_response(true);
    }
    $isRest = $path === SPACEFAST_SPACEPRESS_API_PREFIX
        || str_starts_with($path, SPACEFAST_SPACEPRESS_API_PREFIX . '/')
        || $path === SPACEFAST_SPACEPRESS_IDENTITY_API_PREFIX
        || str_starts_with($path, SPACEFAST_SPACEPRESS_IDENTITY_API_PREFIX . '/')
        || (
            _stattic_spacepress_is_legacy_typedpress($manifest)
            && (
                $path === '/wp-json/typedpress-identity'
                || str_starts_with($path, '/wp-json/typedpress-identity/')
                || $path === '/wp-json/typedpress/v1'
                || str_starts_with($path, '/wp-json/typedpress/v1/')
            )
        );
    // Resolve the HTML injection payload once before WordPress boots (so Pass 1
    // captures raw $_GET before wp_magic_quotes() and Pass 2 can start the
    // filter on plugins_loaded before Prebuilt::serve() exits).
    if (!array_key_exists('html_insert_payload', $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT'])) {
        $insertPayload = null;
        if (!$isRest && _stattic_spacepress_html_insert_path_allowed($path, $manifest)) {
            require_once __DIR__ . '/html-insert.php';
            $insertPayload = _stattic_html_insert_payload(
                is_array($context['serving'] ?? null) ? $context['serving'] : []
            );
        }
        $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT']['html_insert_payload'] = $insertPayload;
    }
    if (!empty($GLOBALS['SPACEFAST_RUNTIME_DOCUMENT_ROOT_REENTRY'])) {
        return true;
    }

    if (!defined('WP_USE_THEMES')) {
        define('WP_USE_THEMES', !$isRest);
    }
    require_once dirname((string) $context['private_root'], 2) . '/wp-load.php';
    _stattic_wordpress_lane_refuse_page_cache();
    _stattic_spacepress_stream_begin();
    wp();
    // If code during wp() cleared all output buffers and returned instead of
    // exiting, re-establish the document isolation stream before rendering so
    // template output still reclaims PHP's header callback (isolation + cache ceiling).
    if (empty($GLOBALS['SPACEFAST_DOCUMENT_ISOLATION_STREAM_ACTIVE'])
        && function_exists('_stattic_document_isolation_stream_begin')) {
        _stattic_document_isolation_stream_begin();
    }
    if ($isRest) {
        $restRoute = substr($path, strlen('/wp-json'));
        $restRequest = new WP_REST_Request($method === 'HEAD' ? 'GET' : $method, $restRoute);
        $restRequest->set_query_params($_GET);
        $rawBody = _stattic_bounded_request_body(1048576);
        if (is_string($rawBody)) {
            $restRequest->set_body($rawBody);
        }
        $server = rest_get_server();
        $response = $server->dispatch($restRequest);
        $server->send_headers($response->get_headers());
        http_response_code($response->get_status());
        header('Content-Type: application/json; charset=utf-8', true);
        _stattic_enforce_document_isolation();
        if ($method !== 'HEAD') {
            echo json_encode($server->response_to_data($response, false), JSON_UNESCAPED_SLASHES);
        }
        _stattic_spacepress_stream_end();
        exit;
    }
    require ABSPATH . WPINC . '/template-loader.php';
    _stattic_spacepress_stream_end();
    exit;
}

/**
 * The one per-request principal resolver for a SpacePress request: the account
 * the live Space session names becomes `SPACEFAST_CONTENT_PRINCIPAL` (as the
 * WordPress REST door resolves it in loader/request.php), and the Space role it
 * holds now becomes `SPACEFAST_SPACE_ROLE`. Enforcement already admitted the
 * request; this only names who WordPress attributes it to. An open Space loads
 * access code only for a browser holding an account-format session cookie. An
 * unsafe method, or a REST call that could override to one, acts as the person
 * only from this Space's own origin, so a cross-site form or link never acts
 * as them. Idempotent.
 */
function _stattic_spacepress_resolve_visitor(array $serving, string $host, string $path, string $method, ?string $privateRoot = null): void
{
    if (array_key_exists('SPACEFAST_SPACE_ROLE', $GLOBALS)) {
        return;
    }
    $GLOBALS['SPACEFAST_SPACE_ROLE'] = null;
    if (!function_exists('_stattic_session_cookie_name')) {
        require_once __DIR__ . '/../runtime/access-rules.php';
    }
    $cookie = $_COOKIE[_stattic_session_cookie_name()] ?? null;
    if (!is_string($cookie) || !str_starts_with($cookie, 'sfv2_') || $host === '') {
        // SpacePress Admin (/wp-admin/new/*) runs on the visitor lane; honor a
        // verified content-admin session cookie minted by sp-admin.php even when
        // the browser does not also hold an sfv2_ cookie on this host.
        if ($privateRoot !== null && $host !== '' && ($path === '/wp-admin/new' || str_starts_with($path, '/wp-admin/new/'))) {
            _stattic_spacepress_resolve_content_admin_session($serving, $host, $method, $privateRoot);
        }
        return;
    }
    // WordPress's REST server honors `_method` and X-HTTP-Method-Override, so
    // a REST GET acts as the person only under the REST door's cookie rule.
    require_once __DIR__ . '/content-admin.php';
    if (_stattic_content_rest_request_path($path, $_GET)) {
        require_once __DIR__ . '/wordpress-rest.php';
        if (!_stattic_wordpress_rest_cookie_allowed($host)) {
            return;
        }
    }
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        require_once __DIR__ . '/request-origin.php';
        if (!_stattic_access_same_origin_post($host)) {
            return;
        }
    }
    require_once __DIR__ . '/../runtime/access-rules.php';
    if (!isset($GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'])) {
        // Only a request a SpacePress app serves resolves its visitor.
        $principal = _stattic_access_wordpress_principal($serving, $host, $path, true);
        if ($principal !== null) {
            $GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'] = $principal;
            $GLOBALS['SPACEFAST_CONTENT_WORDPRESS_ROLE'] = $principal['wordpress_role'];
        }
    }
    $GLOBALS['SPACEFAST_SPACE_ROLE'] = _stattic_spacepress_space_role($serving, $host);
    if (!isset($GLOBALS['SPACEFAST_CONTENT_PRINCIPAL']) && $privateRoot !== null && $host !== '' && ($path === '/wp-admin/new' || str_starts_with($path, '/wp-admin/new/'))) {
        _stattic_spacepress_resolve_content_admin_session($serving, $host, $method, $privateRoot);
    }
}

function _stattic_spacepress_resolve_content_admin_session(array $serving, string $host, string $method, string $privateRoot): void
{
    if (isset($GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'])) {
        return;
    }
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        require_once __DIR__ . '/request-origin.php';
        if (!_stattic_access_same_origin_post($host)) {
            return;
        }
    }
    require_once __DIR__ . '/content-admin.php';
    $cookieName = _stattic_content_admin_cookie_name();
    $token = is_string($_COOKIE[$cookieName] ?? null) ? $_COOKIE[$cookieName] : '';
    if ($token === '') {
        return;
    }
    $session = _stattic_content_admin_verify_session($privateRoot, $token, $host);
    if ($session === null) {
        return;
    }
    $servingSpaceId = is_string($serving['space_id'] ?? null) ? $serving['space_id'] : '';
    if ($servingSpaceId !== '' && !hash_equals($servingSpaceId, (string) ($session['space_id'] ?? ''))) {
        return;
    }
    $GLOBALS['SPACEFAST_CONTENT_ADMIN_USER_ID'] = $session['user_id'];
    $GLOBALS['SPACEFAST_CONTENT_ADMIN_SESSION_EXPIRES_AT'] = $session['expires_at'];
    $GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'] = $session['principal'];
    $GLOBALS['SPACEFAST_CONTENT_WORDPRESS_ROLE'] = $session['wordpress_role'];
}

/**
 * The account the live Space session names, and the strongest role a single
 * whole-Space Grant gives it now. A Grant on one folder or one preview is
 * access to that folder or preview, not a role in the app, so only a Grant on
 * every path (`/**`, no excludes), on the live target, with no use limit,
 * network rule or frame origin counts. Capabilities never combine across
 * Grants. Null for an anonymous visitor, a runtime bearer, or a version or
 * branch host that serves the Space's own WordPress.
 *
 * A preview bound to its own database (spacepress-preview.php) is the
 * exception: it starts with no accounts, so the person's live Space role is
 * lent there too, and the Space's team runs its admin. The role reaches only
 * that preview's data.
 *
 * @return array{role: string, issuer: string, subject: string}|null
 */
function _stattic_spacepress_space_role(array $serving, string $host): ?array
{
    if (_stattic_platform_bearer_token_from_request() !== null) {
        return null;
    }
    if (_stattic_grant_target($serving) !== ['kind' => 'live'] && !_stattic_spacepress_serves_preview($serving)) {
        return null;
    }
    $identity = _stattic_current_session_identity($serving, $host);
    $account = is_array($identity)
        ? _stattic_access_account_identity(_stattic_access_identity_record($identity) ?? [])
        : null;
    $projection = _stattic_authorization_projection_current($serving['authorization'] ?? null);
    if ($account === null || $projection === null) {
        return null;
    }
    $role = _stattic_whole_space_role(
        $projection,
        is_array($identity['authorities'] ?? null) ? $identity['authorities'] : [],
        is_array($identity['emailVerifiedAuthorities'] ?? null) ? $identity['emailVerifiedAuthorities'] : []
    );
    return $role === null ? null : ['role' => $role] + $account;
}

/**
 * Whether this request runs on a preview's own database: the binder's rule
 * (_stattic_spacepress_is_preview), so the WordPress REST door, which resolves
 * the visitor before it selects the app, decides the same as the page lane.
 */
function _stattic_spacepress_serves_preview(array $serving): bool
{
    $privateRoot = _stattic_access_private_root();
    $spaceId = $serving['space_id'] ?? null;
    $versionId = $serving['version_id'] ?? null;
    if ($privateRoot === '' || !is_string($spaceId) || !is_string($versionId)
        || !_stattic_id_valid($spaceId) || !_stattic_id_valid($versionId)) {
        return false;
    }
    require_once __DIR__ . '/spacepress-preview.php';
    return _stattic_spacepress_is_preview($privateRoot, $spaceId, $versionId, $serving);
}

/**
 * The strongest Space role one Grant on the whole live Space gives these
 * authorities now, or null.
 */
function _stattic_whole_space_role(array $projection, array $authorities, array $verifiedAuthorities): ?string
{
    require_once __DIR__ . '/space-roles.php';
    $best = null;
    foreach (_stattic_grant_candidates($projection, $authorities) as $grant) {
        if (
            !is_array($grant)
            || ($grant['include'] ?? null) !== [['**']]
            || ($grant['exclude'] ?? null) !== []
            || ($grant['target'] ?? null) !== ['kind' => 'live']
            || ($grant['maxUses'] ?? null) !== null
            || ($grant['network'] ?? null) !== null
            || ($grant['frameOrigin'] ?? null) !== null
        ) {
            continue;
        }
        $alone = ['grantIndex' => ['public' => ['fallback' => [$grant]], 'authorities' => []]] + $projection;
        $capabilities = _stattic_grant_decision($alone, '/', ['kind' => 'live'], [], $verifiedAuthorities, '', '', false, true)['capabilities'];
        if (!in_array('page.view', $capabilities, true)) {
            continue;
        }
        $role = _stattic_space_role_for_capabilities($capabilities);
        if ($best === null || _stattic_space_role_rank($role) > _stattic_space_role_rank($best)) {
            $best = $role;
        }
    }
    return $best;
}

/**
 * Before the app mounts, the platform's own credentials leave the request: the
 * Space session cookie and the platform bearer header. They admitted the
 * request and named its principal above; the app's code (its route handlers
 * read every request header) sees only the application's own cookies.
 */
function _stattic_spacepress_scrub_platform_credentials(): void
{
    require_once __DIR__ . '/upstream-relay.php';
    foreach (STATTIC_PLATFORM_CREDENTIAL_REQUEST_HEADERS as $header) {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
        unset($_SERVER[$key], $_SERVER['REDIRECT_' . $key]);
    }
    $cookie = is_string($_SERVER['HTTP_COOKIE'] ?? null) ? _stattic_cookie_header_without_platform_cookies($_SERVER['HTTP_COOKIE']) : '';
    unset($_SERVER['HTTP_COOKIE']);
    if ($cookie !== '') {
        $_SERVER['HTTP_COOKIE'] = $cookie;
    }
    foreach (array_keys($_COOKIE) as $name) {
        if (_stattic_platform_cookie_name((string) $name)) {
            unset($_COOKIE[$name]);
        }
    }
}

// SpacePress jobs run from the Space's own traffic. Core's shutdown check sends
// its cron request to /__spacefast/preview-cron.php on the request's host, and
// a request that queued due work calls the same entrypoint for the queue. The stock /wp-cron.php stays in the visitor lane, where
// a private Space refuses a request with no visitor session. The request carries
// a token that names the Space, the version and whether it is live or a preview,
// and lasts two minutes. The key never leaves the box's private root. The path,
// header and key keep the names boxes already serve.

const STATTIC_SPACEPRESS_CRON_TTL_SECONDS = 120;
const STATTIC_SPACEPRESS_CRON_HEADER = 'Spacefast-Preview-Cron';
// A call with this query runs only the Action Scheduler queue.
const STATTIC_SPACEPRESS_CRON_QUEUE_QUERY = 'sp_queue';

function _stattic_spacepress_cron_token(string $privateRoot, string $spaceId, string $versionId, bool $preview): string
{
    require_once __DIR__ . '/storage.php';
    $key = _stattic_lazy_minted_secret($privateRoot, 'preview-cron-key', 32);
    if (!is_string($key)) throw new RuntimeException('The cron key is unavailable.');
    $encoded = _stattic_base64url_encode((string) json_encode([
        'space_id' => $spaceId,
        'version_id' => $versionId,
        'preview' => $preview,
        'exp' => time() + STATTIC_SPACEPRESS_CRON_TTL_SECONDS,
    ]));
    return $encoded . '.' . hash_hmac('sha256', $encoded, $key);
}

/** @return array{space_id:string,version_id:string,preview:bool,exp:int}|null */
function _stattic_spacepress_cron_verify(string $privateRoot, string $token): ?array
{
    require_once __DIR__ . '/storage.php';
    $parts = explode('.', $token);
    if (count($parts) !== 2) return null;
    $key = _stattic_lazy_minted_secret($privateRoot, 'preview-cron-key', 32);
    if (!is_string($key) || !hash_equals(hash_hmac('sha256', $parts[0], $key), $parts[1])) return null;
    $claims = json_decode(_stattic_base64url_decode($parts[0]), true);
    if (!is_array($claims)
        || !is_string($claims['space_id'] ?? null) || !_stattic_id_valid($claims['space_id'])
        || !is_string($claims['version_id'] ?? null) || !_stattic_id_valid($claims['version_id'])
        || !is_bool($claims['preview'] ?? null)
        || !is_int($claims['exp'] ?? null) || $claims['exp'] < time()) {
        return null;
    }
    return $claims;
}

/**
 * The route target, when this host serves exactly this version in this lane
 * now; null otherwise. The spawn and the entrypoint ask the same question.
 */
function _stattic_spacepress_cron_target(string $privateRoot, string $host, string $spaceId, string $versionId, bool $preview): ?array
{
    require_once __DIR__ . '/artifacts.php';
    require_once __DIR__ . '/content-access.php';
    require_once __DIR__ . '/spacepress-preview.php';
    $target = _stattic_content_access_target($privateRoot, $host);
    if (($target['kind'] ?? null) !== 'present'
        || $target['space_id'] !== $spaceId
        || $target['version_id'] !== $versionId
        || _stattic_spacepress_is_preview($privateRoot, $spaceId, $versionId, $target['serving']) !== $preview) {
        return null;
    }
    try {
        if (!$preview && _stattic_spacepress_serving_lane($privateRoot, $spaceId, $versionId) !== 'live') {
            return null;
        }
    } catch (RuntimeException) {
        return null;
    }
    // Cron never seeds: only a preview that is seeded and whole has jobs to run.
    if ($preview && !_stattic_spacepress_preview_ready($privateRoot, $spaceId, $versionId)) {
        return null;
    }
    return $target;
}

/**
 * The origin this request's cron calls go to, or null when it cannot sign one:
 * its host must be the canonical name of a host that serves exactly this
 * version in this lane now. Some requests bind a version on a host that is not
 * its own, such as an ability call on the box hostname, and the entrypoint
 * would refuse those.
 */
function _stattic_spacepress_cron_origin(): ?string
{
    static $origin = false;
    if ($origin !== false) return $origin;
    $context = $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT'];
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $url = rtrim((string) spacefast_content_request_url('/'), '/');
    $canonical = $host !== '' && $host === _stattic_normalize_hostname($host) && parse_url($url, PHP_URL_HOST) === $host;
    $preview = is_array($GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'] ?? null);
    return $origin = $canonical
        && _stattic_spacepress_cron_target($context['private_root'], $host, $context['space_id'], $context['version_id'], $preview) !== null
        ? $url
        : null;
}

/** The signed headers of a cron call from this request. */
function _stattic_spacepress_cron_headers(): array
{
    $context = $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT'];
    return [STATTIC_SPACEPRESS_CRON_HEADER => _stattic_spacepress_cron_token(
        $context['private_root'],
        $context['space_id'],
        $context['version_id'],
        is_array($GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'] ?? null)
    )];
}

/**
 * Core's `cron_request` filter: send the spawn to the engine's cron entrypoint
 * on this request's host. Core turns certificate checks off for its own site;
 * this request verifies them.
 */
function _stattic_spacepress_cron_request(array $request): array
{
    $origin = _stattic_spacepress_cron_origin();
    try {
        if ($origin === null) throw new RuntimeException('The request host does not serve this version.');
        $headers = _stattic_spacepress_cron_headers();
    } catch (Throwable $error) {
        // This request skips the spawn, never the page, and never falls back to
        // the stock /wp-cron.php. Core took its cron lock for this spawn: give it
        // back, so the worker or a later request can run now.
        error_log('SpacePress cron spawn skipped: ' . $error->getMessage());
        if (get_transient('doing_cron') === ($request['key'] ?? null)) delete_transient('doing_cron');
        $request['url'] = '';
        return $request;
    }
    $query = parse_url((string) ($request['url'] ?? ''), PHP_URL_QUERY);
    $request['url'] = $origin . STATTIC_RUNTIME_PREVIEW_CRON_PATH . (is_string($query) && $query !== '' ? '?' . $query : '');
    $args = is_array($request['args'] ?? null) ? $request['args'] : [];
    $args['sslverify'] = true;
    $args['headers'] = (is_array($args['headers'] ?? null) ? $args['headers'] : []) + $headers;
    $request['args'] = $args;
    return $request;
}

/**
 * Turn core's cron back on for this request (engine/loader/wordpress.php turns
 * it off for every request), send it through the entrypoint, and start the
 * Action Scheduler queue from a request that queued due work.
 */
function _stattic_spacepress_cron_install(): void
{
    add_action('init', 'wp_cron');
    add_filter('cron_request', '_stattic_spacepress_cron_request');
    // Before core's shutdown check (priority 10) takes its cron lock: a request
    // that could not sign the call takes no lock at all.
    add_action('shutdown', static function (): void {
        if (_stattic_spacepress_cron_origin() === null) remove_action('shutdown', '_wp_cron');
    }, 9);
    // Action Scheduler's queue event fires once a minute, and a page view can use
    // that minute up. A request that queued due work starts the queue itself,
    // after everything else it does, with a call of its own that writes no
    // schedule and takes no lock.
    add_action('action_scheduler_stored_action', static function (): void {
        if (PHP_SAPI === 'cli' || wp_doing_cron() || has_action('shutdown', '_stattic_spacepress_cron_queue_due') !== false) return;
        add_action('shutdown', '_stattic_spacepress_cron_queue_due', PHP_INT_MAX);
    });
}

function _stattic_spacepress_cron_queue_due(): void
{
    if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) return;
    $origin = _stattic_spacepress_cron_origin();
    if ($origin === null || !ActionScheduler::is_initialized() || !ActionScheduler::store()->has_pending_actions_due()) return;
    try {
        $headers = _stattic_spacepress_cron_headers();
    } catch (Throwable $error) {
        error_log('SpacePress queue run skipped: ' . $error->getMessage());
        return;
    }
    wp_remote_post($origin . STATTIC_RUNTIME_PREVIEW_CRON_PATH . '?' . STATTIC_SPACEPRESS_CRON_QUEUE_QUERY . '=1', [
        'timeout' => 0.01,
        'blocking' => false,
        'sslverify' => true,
        'headers' => $headers,
    ]);
}
