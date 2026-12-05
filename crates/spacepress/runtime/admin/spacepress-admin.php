<?php
/**
 * Plugin Name: SpacePress Admin
 * Description: The default admin for SpacePress apps: WordPress and SpacePress's collections, tables, media and globals at /wp-admin/new/. Classic wp-admin stays available.
 * Version: {{spVersion}}
 * Requires at least: {{wpVersion}}
 * Requires PHP: {{phpVersion}}
 * Requires Plugins: spacepress-runtime
 * License: GPL-2.0-or-later
 * Text Domain: spacepress-admin
 *
 * @package SpacePress_Admin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SP_ADMIN_VERSION', '{{spVersion}}' );
define( 'SP_ADMIN_FILE', __FILE__ );
// The admin mount: `/wp-admin/new/<route>` routes through WordPress to `admin.php?page=spacepress-admin`.
define( 'SP_ADMIN_REWRITE_REGEX', '^wp-admin/new(?:/(.*))?$' );
define( 'SP_ADMIN_REWRITE_OPTION', 'sp_admin_rewrite' );

register_activation_hook( __FILE__, 'sp_admin_activate' );
register_deactivation_hook( __FILE__, 'sp_admin_deactivate' );
// The app plugin registers itself with the runtime at plugins_loaded priority 1; decide after it.
add_action( 'plugins_loaded', 'sp_admin_boot', 5 );

/**
 * Register the admin only when a SpacePress app is active; otherwise say so once and do nothing.
 */
function sp_admin_boot() {
	if ( ! sp_admin_has_app() ) {
		add_action(
			'admin_notices',
			static function () {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'SpacePress Admin: no SpacePress app is active on this site, so the admin is not available.', 'spacepress-admin' ) . '</p></div>';
			}
		);
		return;
	}

	require_once __DIR__ . '/lib/load-libs.php';

	add_action( 'init', 'sp_admin_add_rewrite_rule' );
	add_filter( 'query_vars', 'sp_admin_query_vars' );
	add_filter( 'do_parse_request', 'sp_admin_front_request', -10 );
	add_action( 'admin_menu', 'sp_admin_menu_page' );
	add_action( 'admin_init', 'sp_admin_render_page' );
	add_action( 'admin_init', 'sp_admin_handle_iframe_mode' );
	add_action( 'admin_init', 'sp_admin_redirect_classic_page', 1 );
	add_filter( 'login_redirect', 'sp_admin_login_redirect', 10, 3 );
	add_filter( 'plugin_row_meta', 'sp_admin_plugin_meta_links', 10, 2 );
}

/**
 * Register `/wp-admin/new/*` as a standard WordPress rewrite rule routed through `index.php`.
 *
 * Unlike `non_wp_rules`, this never writes `.htaccess` or patches `mod_rewrite_rules`, so it
 * works identically on nginx (Pressable/Spacefast), Apache, and read-only containers.
 */
function sp_admin_add_rewrite_rule() {
	add_rewrite_rule( SP_ADMIN_REWRITE_REGEX, 'index.php?sp_admin_route=$matches[1]', 'top' );
}

/**
 * Expose the `sp_admin_route` query variable for the standard WordPress rewrite rule.
 *
 * @param string[] $vars Public query variables.
 * @return string[]
 */
function sp_admin_query_vars( $vars ) {
	$vars[] = 'sp_admin_route';
	return $vars;
}

/**
 * Whether the rule is recorded as written for this version of SpacePress Admin (read without writing).
 *
 * @return bool
 */
function sp_admin_rewrite_recorded() {
	return get_option( SP_ADMIN_REWRITE_OPTION ) === SP_ADMIN_VERSION;
}

/**
 * Records the rule as written for this version, after the caller flushed the rules with it registered.
 */
function sp_admin_record_rewrite() {
	update_option( SP_ADMIN_REWRITE_OPTION, SP_ADMIN_VERSION, true );
}

/**
 * Register and soft-flush WordPress rewrite rules on plugin activation (database only, never `.htaccess`).
 */
function sp_admin_activate() {
	if ( ! sp_admin_has_app() ) {
		return;
	}
	sp_admin_add_rewrite_rule();
	flush_rewrite_rules( false );
	sp_admin_record_rewrite();
}

/**
 * Remove the rewrite rule and recorded rewrite state and soft-flush WordPress rewrite rules on deactivation.
 */
function sp_admin_deactivate() {
	global $wp_rewrite;
	remove_action( 'init', 'sp_admin_add_rewrite_rule' );
	if ( $wp_rewrite instanceof WP_Rewrite ) {
		unset( $wp_rewrite->extra_rules_top[ SP_ADMIN_REWRITE_REGEX ] );
	}
	delete_option( SP_ADMIN_REWRITE_OPTION );
	flush_rewrite_rules( false );
}

/**
 * The URL of an admin route: the upstream pretty form, `/wp-admin/new/<route>`.
 *
 * @param string $path Route path. Default '/'.
 * @return string
 */
function sp_admin_url( $path = '/' ) {
	return admin_url( 'new/' . ltrim( $path, '/' ) );
}

/**
 * The same route in the form every server serves: wp-admin's `admin.php?page=spacepress-admin&p=<route>`.
 *
 * @param string $path Route path. Default '/'.
 * @return string
 */
function sp_admin_query_url( $path = '/' ) {
	return add_query_arg( 'p', rawurlencode( '/' . ltrim( $path, '/' ) ), admin_url( 'admin.php?page=spacepress-admin' ) );
}

/**
 * True when a SpacePress app is registered with the runtime; the admin has nothing to show otherwise.
 *
 * @return bool
 */
function sp_admin_has_app() {
	return class_exists( '\\SpacePress\\Wp\\Runtime' ) && \SpacePress\Wp\Runtime::plugin() !== null;
}

/**
 * The part of the request path below a mount (`/wp-admin/new`), or null when it isn't under it.
 *
 * @param string $path  Request path.
 * @param string $mount Mount URL.
 * @return string|null
 */
function sp_admin_route_below( $path, $mount ) {
	$base = untrailingslashit( (string) wp_parse_url( $mount, PHP_URL_PATH ) );
	if ( $path === $base || str_starts_with( $path, $base . '/' ) ) {
		return '/' . ltrim( substr( $path, strlen( $base ) ), '/' );
	}
	return null;
}

/**
 * Requests for `/wp-admin/new/<route>` reach WordPress via `index.php` on every web server
 * (nginx/Pressable/Spacefast, Apache, built-in PHP) and redirect to login or wp-admin's query form.
 *
 * @param bool $parse Whether WordPress should parse the request.
 * @return bool
 */
function sp_admin_front_request( $parse ) {
	$uri   = wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared, never printed.
	$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
	$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
	$route = sp_admin_route_below( $path, sp_admin_url( '/' ) );
	if ( null === $route ) {
		return $parse;
	}
	nocache_headers();
	$target = $route . ( '' !== $query ? '?' . $query : '' );
	if ( ! is_user_logged_in() ) {
		wp_safe_redirect( wp_login_url( sp_admin_url( $target ) ), 302 );
		exit;
	}
	// The route's own query travels inside `p`, as the router reads it: beside it, its `page` would
	// replace wp-admin's `page=spacepress-admin`.
	wp_safe_redirect( sp_admin_query_url( $target ), 302 );
	exit;
}

/**
 * Serve the app for `admin.php?page=spacepress-admin` (and `/wp-admin/new/`, which the rule maps there).
 * admin.php has already signed the visitor in (auth_redirect) and built wp-admin's menus.
 */
function sp_admin_render_page() {
	if ( 'spacepress-admin' !== ( $_GET['page'] ?? '' ) || wp_doing_ajax() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a page render, no state change.
		return;
	}
	$request = wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared, never printed.
	$below   = sp_admin_route_below( (string) wp_parse_url( $request, PHP_URL_PATH ), sp_admin_url( '/' ) );
	$pretty  = null !== $below;
	// The menu entry has no route: send it to the mount, like upstream.
	if ( ! $pretty && ! is_string( $_GET['p'] ?? null ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		wp_safe_redirect( sp_admin_url( '/' ) );
		exit;
	}
	if ( ! current_user_can( 'read' ) || \SpacePress\Wp\CoreAccess::viewer() === null ) {
		wp_die( esc_html__( 'You cannot access SpacePress Admin.', 'spacepress-admin' ), '', array( 'response' => 403 ) );
	}
	nocache_headers();
	sp_admin_send_frame_headers();
	require plugin_dir_path( __FILE__ ) . 'lib/pages/admin.php';
	exit;
}

/**
 * After login, WordPress's default destination (wp-admin's index) becomes this admin. A destination
 * the visitor asked for is kept, except the classic dashboard itself, which is the default's own
 * URL; classic wp-admin stays one click away.
 *
 * @param string           $redirect_to The destination.
 * @param string           $requested   The requested destination.
 * @param WP_User|WP_Error $user        The user who signed in.
 * @return string
 */
function sp_admin_login_redirect( $redirect_to, $requested, $user ) {
	if ( ! $user instanceof WP_User || ! $user->has_cap( 'read' ) ) {
		return $redirect_to;
	}
	// WordPress's own default is `/wp-admin/`, and its login form posts it as `redirect_to` even when
	// nobody asked for a page, so `/wp-admin/` itself can't be told apart from the default: it lands
	// here. Every other page a visitor asked for is kept.
	if ( in_array( $redirect_to, array( admin_url(), 'wp-admin/' ), true ) ) {
		return sp_admin_url( '/' );
	}
	return $redirect_to;
}

/**
 * The wp-admin menu entry that opens this admin.
 */
function sp_admin_menu_page() {
	add_menu_page( __( 'SpacePress', 'spacepress-admin' ), __( 'SpacePress', 'spacepress-admin' ), 'read', 'spacepress-admin', '__return_null', 'dashicons-dashboard' );
}

/**
 * @param string[] $links Plugin metadata links.
 * @param string   $file  Plugin file.
 * @return string[]
 */
function sp_admin_plugin_meta_links( $links, $file ) {
	if ( plugin_basename( __FILE__ ) === $file ) {
		$links[] = '<a href="' . esc_url( sp_admin_url( '/' ) ) . '">' . esc_html__( 'Open SpacePress Admin', 'spacepress-admin' ) . '</a>';
	}
	return $links;
}
