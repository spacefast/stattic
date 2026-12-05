<?php
declare(strict_types=1);

// The Spacefast must-use plugin for TypedPress apps. The engine loads it for
// every request that selects a compiled app (loader/wordpress.php), before
// normal plugins and before the app's own identity, so there is nothing to
// install or enable. It connects one app to Spacefast and nothing else:
//
// - who the visitor is: one row per person, keyed by the account the platform
//   knows them as. A signed-in Space visitor is that row on every request
//   (shared/typedpress.php resolves it before WordPress boots), and an app
//   that offers Sign in with Spacefast through its own TypedPress Identity
//   (`tp_identity_providers`) signs them in to the same row
//   (`tp_identity_provider_account`);
// - the person's Space role: lent on each request from the live Space session,
//   never written to WordPress (wordpress/space-role.php), so a narrowed or
//   ended Grant takes it away on the next request;
// - what WordPress may never do for anyone: the installation-wide capabilities
//   stay off, and a row the platform keeps holds no WordPress credential;
// - what the control plane may ask: the bridge runs named abilities only, and
//   `spacefast/runtime-report` answers the service identity alone.
//
// Table bindings stay in deprecated/zero-v2/zero-v2-scope.php. Background work is stock
// WP-Cron and Action Scheduler; this plugin schedules nothing.

require_once __DIR__ . '/../shared/wordpress-scope.php';

const SPACEFAST_TP_REPORT_ABILITY = 'spacefast/runtime-report';
const SPACEFAST_TP_ABILITY_CATEGORY = 'spacefast';
// The only actor the report answers: the control plane's own principal
// (runtimeContentPrincipalAssertion's default service actor).
const SPACEFAST_TP_SERVICE_ACTOR = 'spacefast-control-plane';
// Ability names the bridge may run on a TypedPress Space: core's ability REST
// route and nothing else. The Space Users lane keeps its own allow-list in
// entrypoints/content.php.
const SPACEFAST_TP_BRIDGE_PATH = '~\A/wp-abilities/v1/abilities/([a-z0-9-]+/[a-z0-9-]+)/run(?:\?[^#\s]*)?\z~';
// The provider name in TypedPress Identity: its sign-in starts at
// `/identity/provider/start?provider=spacefast`.
const SPACEFAST_TP_PROVIDER = 'spacefast';
// Where the Space's client sends a provider sign-in back to. A Space client
// accepts only `/__spacefast/oauth/<name>` with no query string
// (apps/control-plane/src/auth/share-oauth-callbacks.ts); shared/typedpress.php
// serves this path as TypedPress Identity's own provider callback.
const SPACEFAST_TP_PROVIDER_CALLBACK_PATH = '/__spacefast/oauth/typedpress';

/** Installed by the loader for a TypedPress binding. Idempotent. */
function spacefast_tp_install(): void
{
    static $installed = false;
    if ($installed || !function_exists('add_action')) return;
    $installed = true;
    require_once __DIR__ . '/content-principals.php';
    require_once __DIR__ . '/space-role.php';
    // The access layer already decided this request may proceed and who it
    // is (a signed-in Space visitor, a runtime bearer, the dashboard editor,
    // or the control plane on the bridge); that principal becomes the
    // WordPress user, after WordPress's own resolvers, so an account the app
    // signed in itself stays that account. A person who signs in through the
    // Spacefast provider below lands on the same row.
    if (function_exists('remove_filter')) {
        remove_filter('determine_current_user', 'spacefast_content_principal_current_user', 1);
        remove_filter('user_has_cap', 'spacefast_content_principal_capabilities', 10);
    }
    if (function_exists('remove_action')) {
        remove_action('plugins_loaded', 'spacefast_content_principal_establish_user', 1);
    }
    $principal = $GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'] ?? null;
    if (is_array($principal) && in_array($principal['kind'] ?? null, ['user', 'service'], true)) {
        // Read-only Space Bar context GET is already same-origin verified by
        // loader/request.php; resolve the verified content-admin user before
        // wp_validate_logged_in_cookie (20) so returning from /wp-admin/ does
        // not trigger WordPress's REST cookie nonce wipeout on GET.
        $barRead = !empty($GLOBALS['SPACEFAST_CONTENT_ADMIN_USER_ID']) && spacefast_sp_is_bar_rest_read();
        add_filter('determine_current_user', 'spacefast_tp_current_user', $barRead ? 15 : 30);
        add_action('plugins_loaded', 'spacefast_tp_establish_user', 1);
        if (($principal['kind'] ?? null) === 'service' || !empty($GLOBALS['SPACEFAST_CONTENT_ADMIN_USER_ID']) || !empty($GLOBALS['SPACEFAST_CONTENT_ADMIN_LAUNCH']) || !empty($GLOBALS['SPACEFAST_CONTENT_REST_BRIDGE'])) {
            add_filter('user_has_cap', 'spacefast_tp_principal_capabilities', 10, 4);
        }
    }
    // The visitor's platform credentials admitted the request and named its
    // principal. Before any app handler runs (routes and actions dispatch from
    // parse_request, admin screens from admin_init), they leave the request:
    // the app's code reads every request header and sees only the
    // application's own cookies. Not earlier: on wp.cloud the access check
    // runs again from wp_loaded (loader/wordpress.php) and reads them.
    add_filter('do_parse_request', 'spacefast_tp_scrub_platform_credentials', PHP_INT_MIN);
    add_action('admin_init', 'spacefast_tp_scrub_platform_credentials', PHP_INT_MIN);
    // Sign in with Spacefast, through SpacePress / TypedPress Identity's provider hook.
    add_filter('sp_identity_providers', 'spacefast_tp_identity_providers');
    add_filter('sp_identity_provider_account', 'spacefast_tp_identity_provider_account', 10, 3);
    add_filter('tp_identity_providers', 'spacefast_tp_identity_providers');
    add_filter('tp_identity_provider_account', 'spacefast_tp_identity_provider_account', 10, 3);
    add_filter('sp_identity_callback_url', 'spacefast_sp_provider_callback_url', 10, 2);
    add_filter('home_url', 'spacefast_tp_provider_callback_url', 20, 2);
    // wp-login.php Share identity routing: register only the hooks that apply
    // to this Space's app-account mode so `has_action('login_form')` stays
    // false on Spaces without app accounts (keeping `<LoginForm />` cacheable).
    spacefast_tp_install_login_hooks();
    // The lent role, from the live Space session on this request.
    add_filter('user_has_cap', 'spacefast_space_role_capabilities', 20, 4);
    // A row the platform keeps authenticates only through the platform: it
    // holds no WordPress password, application password or WordPress session
    // that could outlive the person's Spacefast sign-in or access.
    add_filter('authenticate', 'spacefast_tp_refuse_projected_login', PHP_INT_MAX, 1);
    add_filter('wp_authenticate_user', 'spacefast_tp_refuse_projected_login', PHP_INT_MAX, 1);
    add_filter('check_password', 'spacefast_tp_refuse_projected_password', PHP_INT_MAX, 4);
    add_filter('wp_is_application_passwords_available_for_user', 'spacefast_tp_application_passwords_available', PHP_INT_MAX, 2);
    add_filter('determine_current_user', 'spacefast_tp_refuse_projected_cookie', 25);
    add_filter('wp_pre_insert_user_data', 'spacefast_tp_projected_profile_fields', PHP_INT_MAX, 4);
    add_filter('send_auth_cookies', 'spacefast_tp_refuse_projected_auth_cookie', PHP_INT_MAX, 6);
    add_filter('session_token_manager', 'spacefast_tp_session_token_manager', PHP_INT_MAX);
    add_filter('allow_password_reset', 'spacefast_tp_refuse_projected_password_reset', PHP_INT_MAX, 2);
    add_action('wp_set_password', 'spacefast_tp_undo_projected_password', PHP_INT_MAX, 3);
    add_action('wp_create_application_password', 'spacefast_tp_undo_projected_application_password', PHP_INT_MAX, 2);
    add_filter('rest_request_before_callbacks', 'spacefast_tp_projected_rest_guard', 5, 3);
    // Whoever the user is, installation-wide capabilities stay off: every
    // Space shares one WordPress installation.
    add_filter('user_has_cap', 'spacefast_tp_installation_ceiling', PHP_INT_MAX, 4);
    add_action('wp_abilities_api_categories_init', 'spacefast_tp_register_ability_category');
    add_action('wp_abilities_api_init', 'spacefast_tp_register_abilities');
    add_action('rest_api_init', 'spacefast_sp_register_bar_rest_route');
    // COMPAT(pre-spacepress-return-link): remove once spacepress-source.zip bundles spacefast/spacepress#660.
    add_filter('sp_admin_boot_context', 'spacefast_sp_admin_return_link_compat', 20);
}

/**
 * Register the `wp-login.php` Share routing hooks for this Space's app-account
 * mode. `login_form` is registered only when app accounts are enabled so
 * SpacePress's `LoginView::form()` (`has_action('login_form')`) stays cacheable
 * when app accounts are off.
 */
function spacefast_tp_install_login_hooks(): void
{
    if (!function_exists('add_action') || !function_exists('add_filter')) {
        return;
    }
    if (spacefast_tp_has_app_accounts()) {
        add_action('login_form', 'spacefast_tp_render_login_form_spacefast_option', 20);
        add_filter('sp_login_providers', 'spacefast_tp_login_providers');
        return;
    }
    add_filter('login_url', 'spacefast_tp_login_url', 20, 3);
    add_filter('logout_url', 'spacefast_tp_logout_url', 20, 2);
    add_action('login_init', 'spacefast_tp_login_init', 1);
}

/** Whether this Space enables app-owned user accounts (Space Users or SpacePress identity). */
function spacefast_tp_has_app_accounts(): bool
{
    require_once __DIR__ . '/../shared/spacepress.php';
    $serving = is_array($GLOBALS['SPACEFAST_PAGE_SERVING'] ?? null)
        ? $GLOBALS['SPACEFAST_PAGE_SERVING']
        : [];
    $root = is_string($GLOBALS['SPACEFAST_SPACEPRESS_ROOT'] ?? null)
        ? $GLOBALS['SPACEFAST_SPACEPRESS_ROOT']
        : '';
    $manifest = $root !== '' ? _stattic_spacepress_manifest($root) : null;
    return _stattic_spacepress_has_app_accounts($serving, $manifest);
}

/** Build a Share endpoint URL (`/__spacefast/sign-in` or `/__spacefast/access/logout`) with a safe return path. */
function spacefast_tp_share_auth_url(string $endpointPath, string $redirect = ''): string
{
    require_once __DIR__ . '/../shared/content-admin.php';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $returnPath = _stattic_content_admin_wp_login_return_path($host, $redirect);
    $origin = function_exists('spacefast_content_request_origin')
        ? spacefast_content_request_origin()
        : '';
    $base = ($origin !== '' ? $origin : '') . $endpointPath;
    return $returnPath !== '/'
        ? $base . '?return=' . rawurlencode($returnPath)
        : $base;
}

/** Point WordPress login URLs to Share when this Space has no app accounts. */
function spacefast_tp_login_url(mixed $loginUrl, mixed $redirect = '', mixed $forceReauth = false): mixed
{
    if (spacefast_tp_has_app_accounts()) {
        return $loginUrl;
    }
    $endpoint = defined('STATTIC_SHARE_OAUTH_START_PATH')
        ? STATTIC_SHARE_OAUTH_START_PATH
        : '/__spacefast/sign-in';
    return spacefast_tp_share_auth_url($endpoint, is_string($redirect) ? $redirect : '');
}

/** Point WordPress logout URLs to Share when this Space has no app accounts. */
function spacefast_tp_logout_url(mixed $logoutUrl, mixed $redirect = ''): mixed
{
    if (spacefast_tp_has_app_accounts()) {
        return $logoutUrl;
    }
    $endpoint = defined('STATTIC_ACCESS_LOGOUT_PATH')
        ? STATTIC_ACCESS_LOGOUT_PATH
        : '/__spacefast/access/logout';
    return spacefast_tp_share_auth_url($endpoint, is_string($redirect) ? $redirect : '');
}

/** Defense-in-depth on `wp-login.php`: refuse direct form POSTs when app accounts are off. */
function spacefast_tp_login_init(): void
{
    if (spacefast_tp_has_app_accounts()) {
        return;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        if (function_exists('_stattic_problem_response')) {
            _stattic_problem_response(
                405,
                'wp_login_disabled',
                'Direct WordPress login is disabled on this Space. Sign in with Spacefast.',
                [],
                [
                    'Allow' => 'GET, HEAD',
                    'Cache-Control' => 'private, no-store',
                ]
            );
        }
        if (function_exists('wp_die')) {
            header('Allow: GET, HEAD', true);
            wp_die('Direct WordPress login is disabled on this Space. Sign in with Spacefast.', 'Method Not Allowed', ['response' => 405]);
        }
    }
}

/** Register "Continue with Spacefast" on `wp-login.php` when app accounts are enabled. */
function spacefast_tp_render_login_form_spacefast_option(): void
{
    if (!spacefast_tp_has_app_accounts()) {
        return;
    }
    $redirect = is_string($_REQUEST['redirect_to'] ?? null) ? (string) $_REQUEST['redirect_to'] : '';
    $endpoint = defined('STATTIC_SHARE_OAUTH_START_PATH')
        ? STATTIC_SHARE_OAUTH_START_PATH
        : '/__spacefast/sign-in';
    $href = spacefast_tp_share_auth_url($endpoint, $redirect);
    $escaped = htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<p class="spacefast-login-option" style="margin:12px 0;">'
        . '<a class="button button-secondary spacefast-continue-button" style="display:block;text-align:center;" href="' . $escaped . '">'
        . 'Continue with Spacefast</a></p>';
}

/** Expose the Spacefast Share sign-in option to SpacePress login surfaces when app accounts are enabled. */
function spacefast_tp_login_providers(mixed $providers): mixed
{
    if (!is_array($providers) || !spacefast_tp_has_app_accounts()) {
        return $providers;
    }
    $endpoint = defined('STATTIC_SHARE_OAUTH_START_PATH')
        ? STATTIC_SHARE_OAUTH_START_PATH
        : '/__spacefast/sign-in';
    $providers[SPACEFAST_TP_PROVIDER] = [
        'id' => SPACEFAST_TP_PROVIDER,
        'label' => 'Continue with Spacefast',
        'url' => $endpoint,
    ];
    return $providers;
}

/**
 * Spacefast as an OpenID provider of the app's TypedPress Identity: the
 * Space's own public client (PKCE, no secret) at the issuer the control plane
 * configured for this Space. A Space without Sign in with Spacefast offers
 * nothing; the app keeps its own providers either way.
 */
function spacefast_tp_identity_providers(mixed $providers): mixed
{
    if (!is_array($providers)) return $providers;
    $issuer = spacefast_tp_account_issuer();
    $spaceId = spacefast_content_space_id();
    if ($issuer === null || $spaceId === '') return $providers;
    $providers[SPACEFAST_TP_PROVIDER] = [
        'issuer' => $issuer,
        'client_id' => 'spacefast-share:' . $spaceId,
        'secret' => '',
        'alg' => 'EdDSA',
    ];
    return $providers;
}

/**
 * The Spacefast provider's redirect URI is the Space's reserved app callback on
 * the host this request arrived on, the one address a Space client accepts.
 * SpacePress Identity asks through `sp_identity_callback_url`.
 */
function spacefast_sp_provider_callback_url(mixed $url, mixed $provider = ''): mixed
{
    if ($provider !== SPACEFAST_TP_PROVIDER) return $url;
    $origin = spacefast_content_request_origin();
    return $origin === '' ? $url : $origin . SPACEFAST_TP_PROVIDER_CALLBACK_PATH;
}

/**
 * Versions built before `sp_identity_callback_url` name the callback with
 * `home_url('/identity/provider/callback?provider=spacefast')`; they keep
 * their own runtime, so this rewrite stays until none serve.
 */
function spacefast_tp_provider_callback_url(mixed $url, mixed $path = ''): mixed
{
    if ($path !== '/identity/provider/callback?provider=' . SPACEFAST_TP_PROVIDER) return $url;
    return spacefast_sp_provider_callback_url($url, SPACEFAST_TP_PROVIDER);
}

/** The Space's Sign in with Spacefast issuer, as its route config names it, or null without one. */
function spacefast_tp_account_issuer(): ?string
{
    $serving = $GLOBALS['SPACEFAST_PAGE_SERVING'] ?? null;
    $issuer = is_array($serving) ? ($serving['authorization']['accessPage']['issuer'] ?? null) : null;
    if (!is_string($issuer) || preg_match('~\Ahttps://[A-Za-z0-9.-]+(?::[0-9]{1,5})?/v1/auth\z~', rtrim($issuer, '/')) !== 1) {
        return null;
    }
    return rtrim($issuer, '/');
}

/**
 * The WordPress user a Sign in with Spacefast identity signs in to: the one row
 * the platform keeps for that person on this Space, found or made, so a person
 * is one user whichever way the platform met them. An identity from any other
 * issuer is the app's own matter.
 */
function spacefast_tp_identity_provider_account(mixed $userId, mixed $issuer, mixed $subject): mixed
{
    if ((int) $userId > 0 || !is_string($issuer) || !is_string($subject)) return $userId;
    $expected = spacefast_tp_account_issuer();
    if ($expected === null || !hash_equals($expected, rtrim($issuer, '/'))
        || preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/', $subject) !== 1) {
        return $userId;
    }
    // Keyed as the Space session keys the account (the runtime's configured
    // account issuer), which a split auth host can put on another origin than
    // the provider's issuer: one person, one row, whichever way they came in.
    $account = function_exists('_stattic_runtime_api_base_url') && _stattic_runtime_api_base_url() !== ''
        ? _stattic_runtime_api_base_url() . '/v1/auth'
        : $expected;
    $found = spacefast_content_principal_ensure_user([
        'kind' => 'user',
        'actor_id' => $subject,
        'issuer' => $account,
        'subject' => $subject,
        'principal_id' => spacefast_content_principal_authority($account, $subject),
        'profile' => [],
    ], false);
    return $found > 0 ? $found : $userId;
}

/**
 * The platform principal as the WordPress user, after WordPress's own
 * resolvers: a user WordPress already identified (an app-local account) wins.
 */
function spacefast_tp_current_user(mixed $currentUser): mixed
{
    if (is_int($currentUser) && $currentUser > 0) return $currentUser;
    return spacefast_content_principal_current_user($currentUser);
}

/** The platform principal's own role (its Grant capabilities), for its own row only. */
function spacefast_tp_principal_capabilities(array $capabilities, array $required, array $arguments, mixed $user): array
{
    $userId = is_object($user) ? (int) ($user->ID ?? 0) : 0;
    $identity = spacefast_content_principal_identity();
    $authority = spacefast_content_principal_user_authority($userId);
    if (!is_array($identity) || ($identity['kind'] ?? null) === 'anonymous' || !is_array($authority)
        || !hash_equals((string) $identity['issuer'], $authority['issuer'])
        || !hash_equals((string) $identity['subject'], $authority['subject'])) {
        return $capabilities;
    }
    return spacefast_content_principal_capabilities($capabilities, $required, $arguments, $user);
}

/** Resolve the WordPress user now, then take the platform's credentials out of the request. */
function spacefast_tp_scrub_platform_credentials(mixed $passthrough = null): mixed
{
    if (function_exists('wp_get_current_user')) wp_get_current_user();
    if (function_exists('_stattic_spacepress_scrub_platform_credentials')) _stattic_spacepress_scrub_platform_credentials();
    return $passthrough;
}

/** As content-principals.php's establish step, after WordPress's own resolvers. */
function spacefast_tp_establish_user(): void
{
    if (!function_exists('get_current_user_id') || get_current_user_id() > 0) return;
    $userId = spacefast_tp_current_user(0);
    if (is_int($userId) && $userId > 0 && function_exists('wp_set_current_user')) wp_set_current_user($userId);
}

/** Whether a WordPress user id is a row the platform keeps for a person or service. */
function spacefast_tp_is_projected(int $userId): bool
{
    return $userId > 0 && spacefast_content_principal_user_authority($userId) !== null;
}

/** Any WordPress password sign-in (wp-login, XML-RPC, wp_authenticate, app Identity's password lane) refuses a platform row. */
function spacefast_tp_refuse_projected_login(mixed $user): mixed
{
    if ($user instanceof WP_User && spacefast_tp_is_projected((int) $user->ID)) {
        return new WP_Error('spacefast_projected_account', 'Sign in to this Space with Spacefast.', ['status' => 403]);
    }
    return $user;
}

/** A password check against a platform row never succeeds, whoever asks. */
function spacefast_tp_refuse_projected_password(mixed $check, mixed $password = null, mixed $hash = null, mixed $userId = null): mixed
{
    return is_numeric($userId) && spacefast_tp_is_projected((int) $userId) ? false : $check;
}

function spacefast_tp_refuse_projected_auth_cookie(mixed $send, mixed $expire = 0, mixed $expiration = 0, mixed $userId = 0): bool
{
    return (bool) $send && !(is_numeric($userId) && spacefast_tp_is_projected((int) $userId));
}

/**
 * WordPress keeps no session for a platform row: its session store holds none,
 * so any WordPress auth cookie for that row validates for nobody. The person's
 * session is TypedPress Identity's, which signs out with them. The platform's
 * editor session (content-admin.php) mints its own WordPress session for the
 * row it signs in, and keeps the stock store.
 */
function spacefast_tp_session_token_manager(mixed $manager): mixed
{
    if (!empty($GLOBALS['SPACEFAST_CONTENT_ADMIN_USER_ID']) || !empty($GLOBALS['SPACEFAST_CONTENT_ADMIN_LAUNCH'])) return $manager;
    require_once __DIR__ . '/typedpress-session-tokens.php';
    return 'Spacefast_TP_Session_Tokens';
}

function spacefast_tp_refuse_projected_password_reset(mixed $allow, mixed $userId): mixed
{
    return is_numeric($userId) && spacefast_tp_is_projected((int) $userId)
        ? new WP_Error('spacefast_projected_account', 'This account signs in with Spacefast.')
        : $allow;
}

/** A platform row keeps the random password it was created with: any other is replaced at once. */
function spacefast_tp_undo_projected_password(mixed $password, mixed $userId): void
{
    static $undoing = false;
    if ($undoing || !is_numeric($userId) || !spacefast_tp_is_projected((int) $userId)) return;
    $undoing = true;
    wp_set_password(bin2hex(random_bytes(32)), (int) $userId);
    $undoing = false;
}

function spacefast_tp_undo_projected_application_password(mixed $userId, mixed $item): void
{
    if (!is_numeric($userId) || !spacefast_tp_is_projected((int) $userId) || !class_exists('WP_Application_Passwords')) return;
    WP_Application_Passwords::delete_all_application_passwords((int) $userId);
}

function spacefast_tp_application_passwords_available(mixed $available, mixed $user): bool
{
    return (bool) $available && !($user instanceof WP_User && spacefast_tp_is_projected((int) $user->ID));
}

/**
 * A WordPress auth cookie names a platform row only when the platform minted
 * it for this request's own principal (the content-admin editor session
 * resolves before this). Otherwise the row is not this request's user.
 */
function spacefast_tp_refuse_projected_cookie(mixed $currentUser): mixed
{
    if (!is_int($currentUser) || $currentUser < 1 || !spacefast_tp_is_projected($currentUser)) return $currentUser;
    if (($GLOBALS['SPACEFAST_CONTENT_ADMIN_USER_ID'] ?? null) === $currentUser) return $currentUser;
    $identity = spacefast_content_principal_identity();
    $authority = spacefast_content_principal_user_authority($currentUser);
    return is_array($identity) && is_array($authority) && ($identity['kind'] ?? null) !== 'anonymous'
        && hash_equals((string) $identity['issuer'], $authority['issuer'])
        && hash_equals((string) $identity['subject'], $authority['subject'])
        ? $currentUser : 0;
}

/**
 * A platform row's own profile edits keep its platform-controlled fields:
 * password, email, login and nicename stay what they are. Display fields
 * remain editable. A new local row may not take the platform's login prefix.
 */
function spacefast_tp_projected_profile_fields(array $data, bool $update = false, mixed $userId = null, array $userdata = []): array
{
    $id = is_numeric($userId) ? (int) $userId : 0;
    // `spacefast_` logins belong to platform rows (content-principals.php
    // inserts them with that login and the principal meta right after). Any
    // other new account, an app's own sign-up included, gets another login.
    if (!$update && empty($GLOBALS['SPACEFAST_TP_INSERTING_PRINCIPAL'])
        && str_starts_with(strtolower((string) ($data['user_login'] ?? '')), 'spacefast_')) {
        $data['user_login'] = 'tp_' . substr((string) $data['user_login'], strlen('spacefast_'));
    }
    if ($update && spacefast_tp_is_projected($id) && function_exists('get_userdata')) {
        $stored = get_userdata($id);
        if ($stored instanceof WP_User) {
            foreach (['user_pass', 'user_email', 'user_login', 'user_nicename'] as $field) {
                if (array_key_exists($field, $data)) $data[$field] = $stored->data->{$field};
            }
        }
    }
    return $data;
}

/**
 * The users REST endpoint, for a caller on a platform row: no password or
 * email change on any account (core reports success otherwise and the insert
 * filter above keeps the old value), and no searching or ordering by email,
 * which would confirm which local account holds an address.
 */
function spacefast_tp_projected_rest_guard(mixed $response, mixed $handler, mixed $request): mixed
{
    if (!$request instanceof WP_REST_Request || !function_exists('get_current_user_id')
        || !spacefast_tp_is_projected(get_current_user_id())
        || preg_match('#^/wp/v2/users(?:/|$)#i', $request->get_route()) !== 1) {
        return $response;
    }
    if (in_array($request->get_method(), ['POST', 'PUT', 'PATCH'], true)
        && ($request->get_param('password') !== null || $request->get_param('email') !== null)) {
        return new WP_Error('spacefast_projected_credentials', 'This account signs in with Spacefast; its password and email are not changed here.', ['status' => 403]);
    }
    if (strtolower((string) $request->get_param('orderby')) === 'email') $request->set_param('orderby', 'name');
    $search = $request->get_param('search');
    if (is_string($search) && $search !== '') {
        // Without columns, WordPress searches user_email too for a caller with
        // `list_users`. Name the non-email columns explicitly.
        $columns = $request->get_param('search_columns');
        $allowed = array_values(array_diff(is_array($columns) && $columns !== [] ? $columns : ['id', 'username', 'slug', 'name'], ['email']));
        $request->set_param('search_columns', $allowed === [] ? ['name'] : $allowed);
    }
    return $response;
}

/**
 * Installation-wide capabilities stay off for every TypedPress user. One
 * exception: an account the app made itself keeps `manage_options` from its
 * own stored role, which TypedPress reads as its app administrator
 * (WpAuth::map) and which in this binding reaches only the Space's own options
 * table. A lent manager role grants `manage_options` the same way
 * (space-role.php). Everything else on the list is off for everyone.
 *
 * A platform row also never holds `edit_users`, `unfiltered_html`,
 * `edit_files` or `unfiltered_upload`, whatever role reaches this filter:
 * editing another account is changing its email and password, and raw HTML or
 * uploads would run as script on the Space's origin.
 */
function spacefast_tp_installation_ceiling(array $capabilities, array $required = [], array $arguments = [], mixed $user = null): array
{
    $userId = is_object($user) ? (int) ($user->ID ?? 0) : 0;
    // The projected principal filter grants spacefast_manage_content only to
    // this session's own administrator. SpacePress reads manage_options to
    // recognise that person as an administrator of the app.
    $embeddedManager = (isset($GLOBALS['SPACEFAST_ADMIN_EMBED_ORIGIN'])
        && spacefast_content_principal_role() === 'administrator'
        && $userId > 0 && $userId === ($GLOBALS['SPACEFAST_CONTENT_ADMIN_USER_ID'] ?? null)
        && ($capabilities['spacefast_manage_content'] ?? false) === true)
        || (!empty($GLOBALS['SPACEFAST_CONTENT_REST_BRIDGE'])
        && spacefast_content_principal_role() === 'administrator'
        && $userId > 0
        && ($capabilities['spacefast_manage_content'] ?? false) === true);
    $appAdministrator = ($capabilities['manage_options'] ?? false) === true
        && (spacefast_space_role_lent($userId) === 'manager' || (!spacefast_tp_is_projected($userId) && $userId > 0));
    $capabilities = spacefast_content_principal_scope_capabilities($capabilities);
    if ($userId < 1 || spacefast_tp_is_projected($userId)) {
        $capabilities['edit_users'] = false;
        $capabilities['unfiltered_html'] = false;
        $capabilities['edit_files'] = false;
        $capabilities['unfiltered_upload'] = false;
    }
    if ($appAdministrator || $embeddedManager) $capabilities['manage_options'] = true;
    return $capabilities;
}

/** The ability name a bridge path runs, or null for any other REST path. */
function spacefast_tp_bridge_ability(mixed $path): ?string
{
    return is_string($path) && preg_match(SPACEFAST_TP_BRIDGE_PATH, $path, $match) === 1 ? $match[1] : null;
}

function spacefast_tp_register_ability_category(): void
{
    if (!function_exists('wp_register_ability_category') || (function_exists('wp_has_ability_category') && wp_has_ability_category(SPACEFAST_TP_ABILITY_CATEGORY))) return;
    wp_register_ability_category(SPACEFAST_TP_ABILITY_CATEGORY, [
        'label' => 'Spacefast',
        'description' => 'What the Spacefast platform reads from this Space.',
    ]);
}

function spacefast_tp_register_abilities(): void
{
    if (!function_exists('wp_register_ability')) return;
    wp_register_ability(SPACEFAST_TP_REPORT_ABILITY, [
        'label' => 'Runtime report',
        'description' => 'The selected build, its readiness and the engine serving it. No app data.',
        'category' => SPACEFAST_TP_ABILITY_CATEGORY,
        'output_schema' => [
            'type' => 'object',
            'required' => ['space_id', 'version_id', 'app', 'ready', 'engine_revision'],
            'properties' => [
                'space_id' => ['type' => 'string'],
                'version_id' => ['type' => ['string', 'null']],
                'app' => ['type' => ['string', 'null']],
                'compiler' => ['type' => ['string', 'null']],
                'ready' => ['type' => 'boolean'],
                'engine_revision' => ['type' => 'string'],
                'realtime' => ['type' => 'boolean'],
            ],
        ],
        'permission_callback' => 'spacefast_tp_report_permitted',
        'execute_callback' => 'spacefast_tp_report',
        // Not public: no MCP adapter or app client lists it. The bridge names it.
        'meta' => ['annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true], 'show_in_rest' => true],
    ]);
}

/** The report answers the control plane's service actor on the bridge, and nobody else. */
function spacefast_tp_report_permitted(): bool
{
    $principal = $GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'] ?? null;
    return ($GLOBALS['SPACEFAST_TP_BRIDGE_ABILITY'] ?? null) === SPACEFAST_TP_REPORT_ABILITY
        && is_array($principal)
        && ($principal['kind'] ?? null) === 'service'
        && ($principal['actor_id'] ?? null) === SPACEFAST_TP_SERVICE_ACTOR;
}

/** Build identity and readiness, read from the selected immutable version. */
function spacefast_tp_report(): array
{
    require_once __DIR__ . '/../shared/spacepress.php';
    $root = (string) ($GLOBALS['SPACEFAST_SPACEPRESS_ROOT'] ?? ($GLOBALS['SPACEFAST_ZERO_V2_ROOT'] ?? ''));
    $manifest = is_file($root . '/manifest.json') ? json_decode((string) file_get_contents($root . '/manifest.json'), true) : null;
    $ready = is_file($root . '/ready.json') ? json_decode((string) file_get_contents($root . '/ready.json'), true) : null;
    $metadata = is_file(dirname($root) . '/metadata.json') ? json_decode((string) file_get_contents(dirname($root) . '/metadata.json'), true) : null;
    return [
        'space_id' => spacefast_content_space_id(),
        'version_id' => is_array($ready) && is_string($ready['version_id'] ?? null) ? $ready['version_id'] : null,
        'app' => is_array($manifest) && is_string($manifest['app'] ?? null) ? $manifest['app'] : null,
        'compiler' => is_array($metadata) && is_string($metadata['zeroV2']['compiler'] ?? null) ? $metadata['zeroV2']['compiler'] : null,
        'ready' => is_array($ready),
        'engine_revision' => defined('SPACEFAST_RUNTIME_ENGINE_REVISION') ? (string) SPACEFAST_RUNTIME_ENGINE_REVISION : 'unknown',
        // A SpacePress / TypedPress build registers no Zero realtime publisher,
        // and the control plane fans out only `v2` notices, so its pages poll.
        'realtime' => _stattic_spacepress_manifest($root) === null && spacefast_tp_realtime_named($root),
    ];
}

/** Whether the version names a live-update room. The report reads nothing else of it. */
function spacefast_tp_realtime_named(string $compiledRoot): bool
{
    $file = $compiledRoot . '/realtime.json';
    $config = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($config)) return false;
    foreach (['url', 'cast_resource_key', 'cast_ws_url'] as $field) {
        if (!is_string($config[$field] ?? null) || $config[$field] === '') return false;
    }
    return true;
}

/** Register the Space bar's authenticated SpacePress navigation & current-page context route. */
function spacefast_sp_register_bar_rest_route(): void
{
    if (!function_exists('register_rest_route')) return;
    if (!class_exists('\SpacePress\Wp\Runtime') || \SpacePress\Wp\Runtime::plugin() === null) return;
    register_rest_route('spacefast/v1', '/spacepress/bar', [
        'methods' => 'GET',
        'permission_callback' => 'spacefast_sp_bar_can_access',
        'callback' => 'spacefast_sp_bar_rest_callback',
        'args' => [
            'path' => [
                'type' => 'string',
                'default' => '/',
            ],
        ],
    ]);
}

/** Only signed-in users who can manage or edit content see SpacePress navigation in the Space bar. */
function spacefast_sp_bar_can_access(): bool
{
    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) return false;
    if (class_exists('\SpacePress\Wp\CoreAccess') && \SpacePress\Wp\CoreAccess::viewer() === null) return false;
    return function_exists('current_user_can') && (
        current_user_can('edit_posts')
        || current_user_can('edit_pages')
        || current_user_can('manage_options')
    );
}

function spacefast_sp_bar_normalize_path(mixed $raw): string
{
    if (!is_string($raw) || $raw === '') return '/';
    $path = wp_parse_url($raw, PHP_URL_PATH);
    if (!is_string($path) || $path === '' || $path[0] !== '/') return '/';
    return $path;
}

function spacefast_sp_bar_singular_label(string $name, array $collection, mixed $postTypeObj = null): string
{
    $explicit = trim((string) ($collection['singularLabel'] ?? ''));
    if ($explicit !== '') return $explicit;
    if (is_object($postTypeObj) && is_object($postTypeObj->labels ?? null)) {
        $wpSingular = trim((string) ($postTypeObj->labels->singular_name ?? ''));
        if ($wpSingular !== '' && $wpSingular !== trim((string) ($collection['label'] ?? ''))) {
            return $wpSingular;
        }
    }
    $label = trim((string) ($collection['label'] ?? $name));
    if ($label === '') return 'Item';
    if (strlen($label) > 3 && str_ends_with($label, 'ies')) return substr($label, 0, -3) . 'y';
    if (strlen($label) > 2 && str_ends_with($label, 's') && !str_ends_with($label, 'ss')) return substr($label, 0, -1);
    return $label;
}

function spacefast_sp_bar_resolve_current(object $plugin, string $path): ?array
{
    $postId = 0;
    if (function_exists('url_to_postid') && function_exists('home_url')) {
        $postId = (int) url_to_postid(home_url($path));
    }
    if ($postId < 1 && $path === '/' && function_exists('get_option') && get_option('show_on_front') === 'page') {
        $postId = (int) get_option('page_on_front');
    }
    if ($postId < 1 && method_exists($plugin->schema, 'app')) {
        $app = $plugin->schema->app();
        $trimmed = $path === '/' ? '/' : rtrim($path, '/');
        if (is_array($app) && is_array($app['routes'] ?? null)) {
            $routePages = class_exists('\SpacePress\Wp\RoutePages') ? \SpacePress\Wp\RoutePages::instance()?->pages() : null;
            foreach ($app['routes'] as $route) {
                if (!is_array($route) || !is_string($route['pattern'] ?? null) || !is_string($route['id'] ?? null)) continue;
                $pattern = $route['pattern'] === '/' ? '/' : rtrim($route['pattern'], '/');
                if ($pattern !== $trimmed) continue;
                $candidateId = is_array($routePages) ? (int) ($routePages[$route['id']] ?? 0) : 0;
                if ($candidateId < 1 && class_exists('\SpacePress\Wp\ContentPages')) {
                    $candidateId = (int) (\SpacePress\Wp\ContentPages::pageId($route['id']) ?? 0);
                }
                if ($candidateId > 0) {
                    $postId = $candidateId;
                    break;
                }
            }
        }
    }
    if ($postId < 1 || !function_exists('get_post')) return null;
    $post = get_post($postId);
    if (!$post instanceof WP_Post) return null;
    if (
        !function_exists('current_user_can')
        || !current_user_can('edit_post', $post->ID)
        || !current_user_can('read_post', $post->ID)
    ) {
        return null;
    }

    $postTypeObj = function_exists('get_post_type_object') ? get_post_type_object($post->post_type) : null;
    foreach ($plugin->schema->collections() as $colName => $col) {
        if (!is_array($col) || !empty($col['auth']) || !empty($col['ui']['hidden'])) continue;
        if (($col['wp']['postType'] ?? null) !== $post->post_type) continue;
        $singular = spacefast_sp_bar_singular_label((string) $colName, $col, $postTypeObj);
        $editPath = is_string($post->post_name) && $post->post_name !== ''
            ? '/wp-admin/new/collections/' . rawurlencode((string) $colName) . '/' . rawurlencode($post->post_name)
            : '/wp-admin/new/types/' . rawurlencode($post->post_type) . '/edit/' . $post->ID;
        return [
            'label' => 'Edit ' . $singular,
            'title' => trim((string) $post->post_title),
            'path' => $editPath,
            'kind' => 'collection',
        ];
    }

    if (is_object($postTypeObj) && !empty($postTypeObj->show_ui)) {
        $singular = trim((string) ($postTypeObj->labels->singular_name ?? $postTypeObj->labels->name ?? 'Item')) ?: 'Item';
        return [
            'label' => 'Edit ' . $singular,
            'title' => trim((string) $post->post_title),
            'path' => '/wp-admin/new/types/' . rawurlencode($post->post_type) . '/edit/' . $post->ID,
            'kind' => 'post',
        ];
    }
    return null;
}

/** Build the SpacePress navigation and contextual edit payload for the Space bar. */
function spacefast_sp_bar_payload(object $plugin, string $rawPath = '/'): array
{
    $path = spacefast_sp_bar_normalize_path($rawPath);
    $viewer = class_exists('\SpacePress\Wp\CoreAccess') ? \SpacePress\Wp\CoreAccess::viewer() : null;
    $hasAccess = class_exists('\SpacePress\Access') && $viewer !== null;
    $collections = is_array($plugin->schema->collections()) ? $plugin->schema->collections() : [];
    $globals = is_array($plugin->schema->globals()) ? $plugin->schema->globals() : [];
    $frontendEnabled = !method_exists($plugin->schema, 'frontend') || $plugin->schema->frontend() !== false;

    $contentItems = [];
    $commerceItems = [];
    $dataItems = [];
    $createItems = [];
    $ownedPostTypes = ['attachment' => true];
    $mediaRelevant = false;

    foreach ($collections as $name => $collection) {
        if (!is_array($collection)) continue;
        $postType = is_string($collection['wp']['postType'] ?? null) ? $collection['wp']['postType'] : null;
        if ($postType !== null) {
            $ownedPostTypes[$postType] = true;
            $mediaRelevant = true;
        }
        foreach ((array) ($collection['columns'] ?? []) as $col) {
            if (in_array($col['type'] ?? '', ['media', 'mediaList'], true)) $mediaRelevant = true;
        }
        if (!empty($collection['ui']['hidden']) || !empty($collection['auth'])) continue;
        if ($hasAccess) {
            $rules = \SpacePress\Access::collectionRules($collection);
            $readRule = $rules['read'] ?? null;
            if ($readRule !== null && !isset($readRule['fn']) && \SpacePress\Access::evaluate($readRule, $viewer, 'read') === false) {
                continue;
            }
            $createRule = $rules['create'] ?? null;
            $canCreate = $createRule === null || isset($createRule['fn']) || \SpacePress\Access::evaluate($createRule, $viewer, 'create') !== false;
        } else {
            $canCreate = true;
        }

        $label = trim((string) ($collection['label'] ?? $name)) ?: (string) $name;
        $colPath = '/wp-admin/new/collections/' . rawurlencode((string) $name);
        $isCommerce = !empty($collection['commerce']);
        if ($isCommerce) {
            $commerceItems[] = ['label' => $label, 'path' => $colPath, 'icon' => 'store'];
        } elseif ($postType !== null) {
            $contentItems[] = ['label' => $label, 'path' => $colPath, 'icon' => 'post'];
        } else {
            $dataItems[] = ['label' => $label, 'path' => $colPath, 'icon' => 'table'];
        }
        if ($canCreate && !$isCommerce && count($createItems) < 5) {
            $ptObj = $postType !== null && function_exists('get_post_type_object') ? get_post_type_object($postType) : null;
            $createItems[] = [
                'label' => spacefast_sp_bar_singular_label((string) $name, $collection, $ptObj),
                'path' => $colPath . '/-/new',
            ];
        }
    }

    $pagesRelevant = false;
    if (function_exists('sp_admin_pages_relevant')) {
        $pagesRelevant = (bool) sp_admin_pages_relevant();
    } else {
        $app = method_exists($plugin->schema, 'app') ? $plugin->schema->app() : null;
        if ($app === null) {
            $pagesRelevant = true;
        } else {
            foreach ((array) ($app['routes'] ?? []) as $route) {
                if (!empty($route['contentPage']) || str_ends_with((string) ($route['page'] ?? ''), '.md')) {
                    $pagesRelevant = true;
                    break;
                }
            }
        }
        if (!$pagesRelevant && function_exists('wp_count_posts')) {
            $counts = wp_count_posts('page');
            if (is_object($counts)) {
                foreach (['publish', 'draft', 'future', 'pending', 'private'] as $status) {
                    if (!empty($counts->$status)) {
                        $pagesRelevant = true;
                        break;
                    }
                }
            }
        }
    }
    if ($pagesRelevant) $mediaRelevant = true;

    if (function_exists('get_post_types')) {
        $nativeTypes = get_post_types(['show_ui' => true, 'show_in_menu' => true, 'show_in_rest' => true], 'objects');
        foreach ($nativeTypes as $pt) {
            if (!is_object($pt) || !is_string($pt->name ?? null) || isset($ownedPostTypes[$pt->name])) continue;
            if ($pt->name === 'page' && !$pagesRelevant) continue;
            $editCap = is_object($pt->cap ?? null) ? (string) ($pt->cap->edit_posts ?? 'edit_posts') : 'edit_posts';
            if (function_exists('current_user_can') && !current_user_can($editCap)) continue;
            $label = trim((string) ($pt->labels->name ?? $pt->name)) ?: $pt->name;
            $contentItems[] = [
                'label' => $label,
                'path' => '/wp-admin/new/types/' . rawurlencode($pt->name) . '/list',
                'icon' => $pt->name === 'page' ? 'page' : 'post',
            ];
            $createCap = is_object($pt->cap ?? null) ? (string) ($pt->cap->create_posts ?? $editCap) : $editCap;
            if (count($createItems) < 5 && (!function_exists('current_user_can') || current_user_can($createCap))) {
                $singular = trim((string) ($pt->labels->singular_name ?? $label)) ?: $label;
                $createItems[] = [
                    'label' => $singular,
                    'path' => '/wp-admin/new/types/' . rawurlencode($pt->name) . '/new',
                ];
            }
        }
    }

    if (!$mediaRelevant && function_exists('wp_count_posts')) {
        $attCounts = wp_count_posts('attachment');
        if (is_object($attCounts) && !empty($attCounts->inherit)) $mediaRelevant = true;
    }
    if ($mediaRelevant && (!function_exists('current_user_can') || current_user_can('upload_files'))) {
        $contentItems[] = ['label' => 'Media', 'path' => '/wp-admin/new/media', 'icon' => 'media'];
    }

    $siteItems = [];
    if ($frontendEnabled && function_exists('current_user_can') && current_user_can('edit_theme_options')) {
        $siteItems[] = ['label' => 'Styles', 'path' => '/wp-admin/new/design/styles', 'icon' => 'design'];
        $siteItems[] = ['label' => 'Navigation', 'path' => '/wp-admin/new/design/navigation', 'icon' => 'nav'];
        if (function_exists('current_theme_supports') && current_theme_supports('block-templates')) {
            $siteItems[] = ['label' => 'Templates', 'path' => '/wp-admin/new/types/wp_template', 'icon' => 'template'];
        }
    }
    foreach ($globals as $name => $global) {
        if (!is_array($global) || !empty($global['ui']['hidden'])) continue;
        if ($hasAccess) {
            $readRule = \SpacePress\Access::globalRules($global)['read'] ?? null;
            if ($readRule !== null && !isset($readRule['fn']) && \SpacePress\Access::evaluate($readRule, $viewer, 'read') === false) {
                continue;
            }
        }
        $siteItems[] = [
            'label' => trim((string) ($global['label'] ?? $name)) ?: (string) $name,
            'path' => '/wp-admin/new/globals/' . rawurlencode((string) $name),
            'icon' => 'globe',
        ];
    }

    $systemItems = [];
    if (function_exists('current_user_can') && current_user_can('list_users')) {
        $systemItems[] = ['label' => 'Users', 'path' => '/wp-admin/new/users', 'icon' => 'users'];
    }
    if (function_exists('current_user_can') && current_user_can('manage_options')) {
        $systemItems[] = ['label' => 'Settings', 'path' => '/wp-admin/new/settings/general', 'icon' => 'settings'];
    }

    $sections = [];
    if ($contentItems !== []) $sections[] = ['id' => 'content', 'label' => 'Content', 'items' => $contentItems];
    if ($commerceItems !== []) $sections[] = ['id' => 'commerce', 'label' => 'Commerce', 'items' => $commerceItems];
    if ($dataItems !== []) $sections[] = ['id' => 'data', 'label' => 'Data', 'items' => $dataItems];
    if ($siteItems !== []) $sections[] = ['id' => 'site', 'label' => 'Site', 'items' => $siteItems];
    if ($systemItems !== []) $sections[] = ['id' => 'system', 'label' => 'System', 'items' => $systemItems];

    return [
        'adminPath' => '/wp-admin/new/',
        'siteTitle' => function_exists('get_bloginfo') ? trim((string) get_bloginfo('name')) : '',
        'current' => spacefast_sp_bar_resolve_current($plugin, $path),
        'editSitePath' => ($frontendEnabled && function_exists('current_user_can') && current_user_can('edit_theme_options'))
            ? '/wp-admin/new/design/styles'
            : null,
        'create' => $createItems,
        'sections' => $sections,
    ];
}

function spacefast_sp_bar_rest_callback(WP_REST_Request $request): WP_REST_Response
{
    $plugin = class_exists('\SpacePress\Wp\Runtime') ? \SpacePress\Wp\Runtime::plugin() : null;
    if ($plugin === null) {
        return new WP_REST_Response(['code' => 'spacepress_unavailable', 'message' => 'No SpacePress app is active.'], 404);
    }
    $response = new WP_REST_Response(spacefast_sp_bar_payload($plugin, $request->get_param('path')), 200);
    $response->header('Cache-Control', 'private, no-store');
    return $response;
}

/** Whether this request is a safe read-only GET/HEAD for the Space Bar context route. */
function spacefast_sp_is_bar_rest_read(): bool
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') return false;
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if ($path === '/wp-json/spacefast/v1/spacepress/bar') return true;
    $restRoute = is_string($_GET['rest_route'] ?? null) ? $_GET['rest_route'] : '';
    return $restRoute === '/spacefast/v1/spacepress/bar';
}

/**
 * COMPAT(pre-spacepress-return-link): bridge `?return=<relative-path>` for
 * SpacePress 0.3 Admin bundles that predate native `return_path` support
 * (spacefast/spacepress#660). Automatically becomes a no-op once the mounted
 * SpacePress Admin bundle populates `return_path` in `sp_admin_boot_context`.
 */
function spacefast_sp_sanitize_return_path(mixed $raw): ?string
{
    if (!is_string($raw)) return null;
    $value = trim($raw);
    if ($value === '' || strlen($value) > 1024 || $value[0] !== '/' || str_starts_with($value, '//')) {
        return null;
    }
    if (preg_match('/[\\\\\x00-\x20\x7f]/', $value) === 1) return null;
    $pathname = preg_split('/[?#]/', $value, 2)[0] ?? '';
    for ($i = 0; $i < 4; $i++) {
        $pathname = rawurldecode($pathname);
    }
    if (preg_match('#(?:^|/)\.\.(?:/|$)#', $pathname) === 1 || preg_match('/[\\\\\x00-\x1f\x7f]/', $pathname) === 1) {
        return null;
    }
    if (preg_match('#^/wp-admin(?:/|$)#i', $pathname) === 1) return null;
    return $value;
}

function spacefast_sp_admin_return_link_compat(mixed $context): mixed
{
    if (
        !is_array($context)
        || array_key_exists('return_path', $context)
        || !empty($context['embed'])
        || is_string($GLOBALS['SPACEFAST_ADMIN_EMBED_ORIGIN'] ?? null)
    ) {
        return $context;
    }
    $query = $_GET;
    if (is_string($_GET['p'] ?? null)) {
        parse_str((string) wp_parse_url(wp_unslash($_GET['p']), PHP_URL_QUERY), $routeQuery);
        if (is_array($routeQuery)) $query += $routeQuery;
    }
    $explicit = spacefast_sp_sanitize_return_path(is_string($query['return'] ?? null) ? wp_unslash($query['return']) : null);
    static $hooked = false;
    if (!$hooked && function_exists('add_action')) {
        $hooked = true;
        add_action('admin_print_footer_scripts', static function () use ($explicit): void {
            $json = wp_json_encode($explicit, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);
            $script = <<<'JS'
(function(){var KEY='spacepress-admin:return-path';var explicit=__EXPLICIT__;var ok=function(v){if(typeof v!=='string'||!v.length||v.length>1024||v[0]!=='/'||v.slice(0,2)==='//'||/[\\\x00-\x20\x7f]/.test(v))return false;var p=v.split(/[?#]/,1)[0]||'';try{for(var i=0;i<4;i++){var d=decodeURIComponent(p);if(d===p)break;p=d;}}catch(e){return false;}return !/(?:^|\/)\.\.(?:\/|$)/.test(p)&&!/[\\\x00-\x1f\x7f]/.test(p)&&!/^\/wp-admin(?:\/|$)/i.test(p);};var path=ok(explicit)?explicit:null;try{if(path){sessionStorage.setItem(KEY,path);}else if(document.referrer){var ref=new URL(document.referrer);if(ref.origin===location.origin&&ref.pathname.indexOf('/wp-admin/')===0){var saved=sessionStorage.getItem(KEY);if(ok(saved))path=saved;}else{sessionStorage.removeItem(KEY);}}else{sessionStorage.removeItem(KEY);}}catch(e){}if(!path)return;var apply=function(){var a=document.querySelector('.spacepress-admin-site-hub__title');if(!a||a.dataset.sfReturn===path)return;a.dataset.sfReturn=path;a.setAttribute('href',path);a.removeAttribute('target');a.removeAttribute('rel');a.setAttribute('aria-label','Back to '+(path==='/'?'site':path));var urlEl=a.querySelector('.spacepress-admin-site-hub__url');if(urlEl)urlEl.textContent=path==='/'?'← Back to site':'← '+path;var spans=a.querySelectorAll(':scope > span');if(spans.length>1)spans[spans.length-1].style.display='none';};apply();new MutationObserver(apply).observe(document.documentElement,{childList:true,subtree:true});})();
JS;
            echo '<script>' . str_replace('__EXPLICIT__', $json, $script) . '</script>';
        }, 99);
    }
    return $context;
}
