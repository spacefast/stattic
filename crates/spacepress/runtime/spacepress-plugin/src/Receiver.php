<?php
declare(strict_types=1);

namespace SpacePressPlugin;

/**
 * The deploy receiver `spacepress push` talks to, under /wp-json/spacepress-deploy/v1. Callers sign in the way
 * core accepts for REST (an application password from `spacepress login`).
 *
 *   GET  /site                              what this site is and runs
 *   GET  /builds/<build>/baseline           the live build's schema snapshot and migrations
 *   POST /requirements                      install the pinned plugins the site lacks
 *   POST /plugin                            replace this plugin with the one the command line carries
 *   POST /deployments                       register a build; says which trees to upload
 *   POST /deployments/<id>/trees/<kind>     one part of a tree's ZIP
 *   GET  /deployments/<id>/plan             what making it live would install (mounted to inspect)
 *   POST /deployments/<id>/activate         install it and make it live
 *   POST /live                              make an earlier, initialized build live again
 */
final class Receiver {

	private const PART = 1048576;
	/** The most a part may be: the part size the site advertises is at most {@see PART}. */
	private const PART_LIMIT = 16 * 1048576;
	/** A tree's ZIP, all parts together. SpacePress's own runtime tree is about 60 MB unpacked. */
	private const ZIP_LIMIT = 256 * 1048576;
	/** Seconds to wait for the site-wide `deploy` lock when publishing an assembled tree archive. */
	private static int $publish_lock_wait = 30;

	public static function routes(): void {
		$read  = static fn (): bool|\WP_Error => self::authorized( false );
		$write = static fn (): bool|\WP_Error => self::authorized( true );
		$route = static function ( string $path, string $method, callable $handler, callable $permission ): void {
			register_rest_route(
				Site::REST,
				$path,
				array(
					'methods'             => $method,
					'permission_callback' => $permission,
					'callback'            => static function ( \WP_REST_Request $request ) use ( $handler ) {
						try {
							return rest_ensure_response( $handler( $request ) );
						} catch ( Refusal $refusal ) {
							return new \WP_Error( $refusal->problem, $refusal->getMessage(), array( 'status' => $refusal->status ) + $refusal->detail );
						} catch ( LockBusy $busy ) {
							return new \WP_Error( 'sp_busy', $busy->getMessage(), array( 'status' => 503 ) );
						} catch ( \Throwable $error ) {
							return new \WP_Error( 'sp_failed', $error->getMessage(), array( 'status' => 500 ) );
						}
					},
				)
			);
		};
		$build = '(?P<build>[0-9a-f]{64})';
		$id    = '(?P<id>[0-9a-f]{32})';
		$route( '/site', 'GET', array( self::class, 'site' ), $read );
		$route( "/builds/$build/baseline", 'GET', array( self::class, 'baseline' ), $read );
		$route( '/requirements', 'POST', array( self::class, 'requirements' ), $write );
		$route( '/plugin', 'POST', array( self::class, 'plugin' ), $write );
		$route( '/deployments', 'POST', array( self::class, 'create' ), $write );
		$route( "/deployments/$id/trees/(?P<kind>runtime|app)", 'POST', array( self::class, 'part' ), $write );
		$route( "/deployments/$id/plan", 'GET', array( self::class, 'plan' ), $write );
		$route( "/deployments/$id/activate", 'POST', array( self::class, 'activate' ), $write );
		$route( '/live', 'POST', array( self::class, 'live' ), $write );
	}

	/**
	 * `spacepress login` asks for its credential on WordPress's Authorize Application screen. A running
	 * SpacePress app scopes what that screen creates for an agent (read-only, no personal data) and adds its
	 * scope form there; the command line is not an agent, and a scoped credential can't deploy. So for
	 * this one `app_id` the form gets no scope choices, and the credential is left as WordPress makes
	 * it: everything its user can do. The screen says so.
	 */
	public static function authorizeCli(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		// Only for someone who may deploy: anyone else approving this link gets the scoped
		// credential every other approval gets, and the receiver turns it away.
		$callback = wp_parse_url( (string) wp_unslash( $_REQUEST['success_url'] ?? '' ) );
		if ( ( $GLOBALS['pagenow'] ?? '' ) !== 'authorize-application.php' || ( $_REQUEST['app_id'] ?? null ) !== Site::CLI || ! Site::mayDeploy()
			// The command line listens on this machine. A link that names it and sends the
			// credential anywhere else keeps the scope form.
			|| ( $callback['scheme'] ?? '' ) !== 'http' || ( $callback['host'] ?? '' ) !== '127.0.0.1' ) {
			return;
		}
		remove_all_actions( 'wp_authorize_application_password_form' );
		add_action(
			'wp_authorize_application_password_form',
			static function (): void {
				echo '<div class="notice notice-info inline"><p>', esc_html( 'This is the SpacePress command line (spacepress login). The application password it gets is not scoped: it can do everything your account can, and it is what spacepress push deploys with. Revoke it under Users, Profile, Application Passwords.' ), '</p></div>';
			}
		);
	}

	/** The CLI approval runs after the app has scoped a newly created credential. */
	public static function createdPassword( mixed $user, mixed $item, mixed $password, mixed $args ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( ! is_array( $item ) || ! is_array( $args ) || ( $args['app_id'] ?? null ) !== Site::CLI || array_key_exists( 'sp_scope', $args ) || ! Site::deployer( (int) $user ) ) {
			return;
		}
		$passwords = \WP_Application_Passwords::get_user_application_passwords( (int) $user );
		foreach ( $passwords as $i => $stored ) {
			if ( ( $stored['uuid'] ?? null ) === ( $item['uuid'] ?? '' ) && array_key_exists( 'sp_scope', $stored ) ) {
				unset( $passwords[ $i ]['sp_scope'] );
				update_user_meta( (int) $user, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, $passwords );
			}
		}
	}

	/**
	 * Whether this request may use the receiver: every route's permission check, and what {@see Mount}
	 * asks before it loads a deployment's uploaded code. It runs before WordPress initializes there, so
	 * it uses nothing a build supplies.
	 */
	/** The application password this request signed in with (its UUID), or null: a cookie, or nobody. */
	public static function password(): ?string {
		// Resolves the user first; core records the password it accepted while doing so.
		if ( get_current_user_id() === 0 || ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return null;
		}
		$uuid = rest_get_authenticated_app_password();

		return is_string( $uuid ) && '' !== $uuid ? $uuid : null;
	}

	public static function authorized( bool $writes ): bool|\WP_Error {
		if ( ! Site::mayDeploy() ) {
			return new \WP_Error(
				'sp_forbidden',
				is_user_logged_in()
				? 'Deploying a SpacePress app needs an administrator' . ( is_multisite() ? ' of the network' : '' ) . '.'
				: 'Sign in with an application password (spacepress login).',
				array( 'status' => rest_authorization_required_code() )
			);
		}
		// A credential SpacePress scoped for an agent (`wp spacepress identity agent add`) is narrower than its
		// user on purpose. Deploying installs code, which would be a way out of any scope.
		$uuid = function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null;
		if ( is_string( $uuid ) ) {
			$password = \WP_Application_Passwords::get_user_application_password( get_current_user_id(), $uuid );
			if ( is_array( $password ) && ( array_key_exists( 'sp_scope', $password ) || Legacy::scoped( $password ) ) ) {
				return new \WP_Error( 'sp_forbidden', 'This application password is scoped for an agent and cannot deploy. Sign in with spacepress login.', array( 'status' => 403 ) );
			}
		}
		if ( $writes && Site::closed() !== null ) {
			return new \WP_Error( 'sp_closed', Site::closed(), array( 'status' => 403 ) );
		}

		return true;
	}

	public static function site(): array {
		$live     = Site::live();
		$manifest = null === $live ? null : Site::manifest( $live );
		$history  = Site::history();
		$limit    = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		$db_part  = self::maxPacketPartBytes();
		$part     = $limit > 0 ? (int) min( self::PART, intdiv( $limit, 2 ) ) : self::PART;
		$part     = (int) min( $part, $db_part );

		return array(
			'protocol'     => Site::PROTOCOL,
			'plugin'       => SP_PLUGIN_VERSION,
			'pluginHash'   => SP_PLUGIN_HASH,
			// This receiver runs no app code on its own requests and publishes nothing before a
			// build is made live, so `spacepress push --dry-run` may upload to it and plan.
			'dryRun'       => true,
			'home'         => untrailingslashit( home_url() ),
			'name'         => get_bloginfo( 'name' ),
			'multisite'    => is_multisite(),
			'wordpress'    => (string) get_bloginfo( 'version' ),
			'php'          => PHP_VERSION,
			'requirements' => Requirements::checks(),
			'ready'        => Requirements::ready(),
			'server'       => Requirements::server(),
			'installed'    => (object) Requirements::installed(),
			'closed'       => Site::closed() ?? Site::conflict(),
			'setup'        => admin_url( 'admin.php?page=' . Setup::PAGE ),
			// A part is sent as a POST body (bounded by post_max_size) and staged base64-encoded in MySQL (bounded by max_allowed_packet).
			'part'         => $part,
			'live'         => null === $manifest ? null : array(
				'build'    => $live,
				'name'     => $manifest['name'],
				'compiler' => (string) ( $manifest['compiler'] ?? '' ),
				'runtime'  => $manifest['runtime'],
				'app'      => $manifest['app'],
				'at'       => array() === $history ? null : end( $history )['at'],
			),
			'baseline'     => Site::baseline(),
			'mounted'      => Mount::mounted(),
			'mountError'   => Mount::error(),
			'warnings'     => array_values( array_filter( array( Site::exposure() ) ) ),
		);
	}

	/** What the next compile diffs against: the build's schema snapshot and its migration ledger. */
	public static function baseline( \WP_REST_Request $request ): array {
		$manifest = Site::manifest( $request['build'] );
		$app      = null === $manifest ? null : Site::root() . '/app/' . $manifest['app'];
		if ( null === $app || ! is_file( $app . '/snapshot.json' ) ) {
			// Never an older build instead: the database is at this one's schema.
			throw new Refusal(
				'sp_unknown_build',
				$request['build'] === Site::baseline() // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
				? 'The build this site deployed last is no longer in its build store, so the next build has nothing to be compared with. Restore the store directory from a backup.'
				: 'This site has no such build.',
				404
			);
		}
		$migrations = array();
		foreach ( scandir( $app . '/migrations' ) ?: array() as $entry ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep the existing falsey fallback.
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$dir = $app . '/migrations/' . $entry;
			if ( is_dir( $dir ) ) {
				foreach ( array( 'ops.json', 'migration.sql' ) as $file ) {
					if ( is_file( $dir . '/' . $file ) ) {
						$migrations[ $entry . '/' . $file ] = (string) file_get_contents( $dir . '/' . $file );
					}
				}
			}
		}

		return array(
			'build'      => $request['build'],
			'name'       => $manifest['name'],
			'snapshot'   => (string) file_get_contents( $app . '/snapshot.json' ),
			'migrations' => (object) $migrations,
		);
	}

	/** Install the plugins a build needs: `pins` maps each slug to the version and SHA-256 to install. */
	public static function requirements( \WP_REST_Request $request ): array {
		$pins = $request->get_json_params()['pins'] ?? null;
		if ( ! is_array( $pins ) || array() === $pins ) {
			throw new Refusal( 'sp_invalid', 'Send the plugins to install as `pins`.', 400 );
		}
		try {
			$installed = Requirements::install( $pins );
		} catch ( \RuntimeException $error ) {
			throw new Refusal( 'sp_requirements', $error->getMessage(), 502 );
		}

		return array(
			'installed' => $installed,
			'plugins'   => (object) Requirements::installed(),
		);
	}

	/**
	 * Replace this plugin with the uploaded one (`spacepress.zip`, as `spacepress plugin` writes it). A live SpacePress
	 * app turns off plugin uploads in wp-admin, so the command line that deploys also keeps the plugin
	 * current. Whoever may deploy may already install PHP here.
	 */
	public static function plugin( \WP_REST_Request $request ): array {
		$body = $request->get_body();
		if ( '' === $body || strlen( $body ) > 8 * 1048576 || ! hash_equals( (string) $request->get_param( 'sha256' ), hash( 'sha256', $body ) ) ) {
			throw new Refusal( 'sp_invalid', 'The plugin did not arrive whole; send it again.', 400 );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$package = wp_tempnam( 'spacepress.zip' );
		try {
			file_put_contents( $package, $body );
			$archive = new \ZipArchive();
			$slug    = dirname( plugin_basename( SP_PLUGIN_FILE ) );
			if ( $archive->open( $package, \ZipArchive::RDONLY ) !== true || $archive->locateName( 'spacepress/spacepress.php' ) === false || 'spacepress' !== $slug ) {
				throw new Refusal( 'sp_invalid', 'This is not the SpacePress plugin, or the plugin is not installed as wp-content/plugins/spacepress.', 422 );
			}
			for ( $i = 0; $i < $archive->numFiles; $i++ ) {
				if ( ! str_starts_with( (string) $archive->getNameIndex( $i ), 'spacepress/' ) || str_contains( (string) $archive->getNameIndex( $i ), '..' ) ) {
					throw new Refusal( 'sp_invalid', 'The plugin archive holds a file outside spacepress/.', 422 );
				}
			}
			$archive->close();
			$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
			$result   = $upgrader->install( $package, array( 'overwrite_package' => true ) );
			if ( true !== $result ) {
				throw new Refusal( 'sp_plugin', 'Could not replace the SpacePress plugin: ' . ( is_wp_error( $result ) ? $result->get_error_message() : implode( ' ', $upgrader->skin->get_upgrade_messages() ) ), 500 );
			}
		} finally {
			@unlink( $package );
		}

		return array( 'updated' => true );
	}

	/** Register a build by its manifest. Answers with a deployment ID, its token, and the trees to send. */
	public static function create( \WP_REST_Request $request ): array {
		$bytes = $request->get_json_params()['manifest'] ?? null;
		if ( ! is_string( $bytes ) || strlen( $bytes ) > 65536 ) {
			throw new Refusal( 'sp_invalid', 'Send the build manifest as `manifest`.', 400 );
		}
		try {
			$manifest = Site::parseManifest( $bytes );
		} catch ( \RuntimeException $error ) {
			throw new Refusal( 'sp_invalid', $error->getMessage(), 400 );
		}
		if ( Site::conflict() !== null ) {
			throw new Refusal( 'sp_conflict', Site::conflict(), 409 );
		}
		$live    = Site::live();
		$running = null === $live ? null : Site::manifest( $live );
		// A pre-release build named a renamed app for the earlier brand; a current one names it as it is.
		if ( null !== $running && ( Legacy::build( $running ) ? Legacy::appName( $running['name'] ) : $running['name'] ) !== $manifest['name'] ) {
			throw new Refusal( 'sp_other_app', "This site runs the app \"{$running['name']}\". A site runs one SpacePress app; this build is \"{$manifest['name']}\".", 409 );
		}
		$build = hash( 'sha256', $bytes );
		self::current( $manifest, $build );
		// The first build a site takes names its store.
		$root = Site::store();
		Trees::prepare( $root );
		$id    = bin2hex( random_bytes( 16 ) );
		$token = bin2hex( random_bytes( 32 ) );
		// Coordinate manifest writes, baseline/prepared checks, and pending registration under the
		// deployment lock so GC cannot collect a newly written manifest before it is marked pending.
		Site::locked(
			static function () use ( $root, $bytes, $manifest, $id, $token, $build ): void {
				self::current( $manifest, $build );
				if ( ! is_file( "$root/build/$build.json" ) ) {
					Trees::write( $root, "build/$build.json", $bytes );
				}
				$pending        = array_filter( Site::pending(), static fn ( array $record ): bool => (int) ( $record['expires'] ?? 0 ) > time() );
				$pending[ $id ] = array(
					'build'   => $build,
					'token'   => hash( 'sha256', $token ),
					'expires' => time() + HOUR_IN_SECONDS,
					'user'    => get_current_user_id(),
				);
				update_option( Site::PENDING, $pending, false );
			}
		);

		return array(
			'deployment' => $id,
			'token'      => $token,
			'build'      => $build,
			'need'       => array(
				'runtime' => ! is_dir( "$root/runtime/{$manifest['runtime']}" ),
				'app'     => ! is_dir( "$root/app/{$manifest['app']}" ),
			),
		);
	}

	/**
	 * A build carries the migrations from the build it was compiled against. It installs only on top
	 * of that build: when another deployment went live in between, its migrations would be numbered
	 * and planned against a schema the database no longer has.
	 */
	private static function current( array $manifest, ?string $build = null ): void {
		$baseline = Site::baseline();
		if ( ( $manifest['baseline'] ?? null ) !== $baseline ) {
			throw new Refusal(
				'sp_stale',
				null === $baseline
				? 'This build was compiled against another build, and this site has none. Run spacepress push again.'
				: 'Another deployment went live after this build was compiled. Run spacepress push again.',
				409,
				array( 'baseline' => $baseline )
			);
		}
		$prepared = Site::prepared();
		if ( null !== $prepared && $prepared !== $build ) {
			throw new Refusal(
				'sp_prepared_pending',
				"Build $prepared has already prepared database migrations on this site and must be finalized before another build can be deployed.",
				409,
				array(
					'prepared' => $prepared,
					'baseline' => $baseline,
				)
			);
		}
	}

	/** @return array{build: string, manifest: array} */
	private static function deployment( string $id ): array {
		$record = Site::pending()[ $id ] ?? null;
		if ( ! is_array( $record ) || (int) ( $record['expires'] ?? 0 ) <= time() ) {
			throw new Refusal( 'sp_unknown_deployment', 'This deployment is not open: it was finished, or it expired. Run spacepress push again.', 404 );
		}
		$manifest = Site::manifest( (string) $record['build'] );
		if ( null === $manifest ) {
			throw new Refusal( 'sp_unknown_deployment', 'This deployment\'s build is no longer in the store. Run spacepress push again.', 404 );
		}

		return array(
			'build'    => (string) $record['build'],
			'manifest' => $manifest,
		);
	}

	/** Default number of recent builds retained by automatic garbage collection after activation. */
	public const RETAIN_BUILDS = 5;

	/**
	 * One part of a tree's ZIP: `index` of `total`, and the whole ZIP's `sha256`. Parts are staged in
	 * `{prefix}sp__deploy_parts` rather than container-local temp files so multi-node PHP behind load
	 * balancers (Pressable, Spacefast) never loses parts across containers. The last part streams them
	 * back in order, checks the checksum, and publishes the tree if its contents match the build manifest.
	 * Nothing of it is public until the build is made live ({@see activate()}).
	 */
	public static function part( \WP_REST_Request $request ): array {
		$id         = (string) $request['id'];
		$deployment = self::deployment( $id );
		$kind       = (string) $request['kind'];
		$index      = (int) $request->get_param( 'index' );
		$total      = (int) $request->get_param( 'total' );
		$sha        = (string) $request->get_param( 'sha256' );
		if ( $total < 1 || $total > 4096 || $index < 0 || $index >= $total || ! Site::validId( $sha ) ) {
			throw new Refusal( 'sp_invalid', 'A part needs index, total and the ZIP\'s sha256.', 400 );
		}
		$body = $request->get_body();
		if ( '' === $body ) {
			throw new Refusal( 'sp_invalid', 'The part arrived empty; it may be larger than this server accepts (post_max_size).', 413 );
		}
		$max_part = min( self::PART_LIMIT, self::maxPacketPartBytes() );
		if ( $max_part <= 0 ) {
			throw new Refusal( 'sp_db_config', 'MySQL max_allowed_packet is too small to stage deployment uploads; increase max_allowed_packet on the database server.', 500 );
		}
		if ( strlen( $body ) > $max_part ) {
			throw new Refusal( 'sp_invalid', 'The part is larger than this site takes; send parts of the size it names.', 413 );
		}
		$root = Site::store();
		Trees::prepare( $root );

		// Coordinate part staging for this deployment tree via an atomic DB lease row in sp__locks
		// instead of container-local flock().
		return Site::locked(
			static fn (): array => self::store( $root, $id, $deployment, $kind, $index, $total, $sha, $body ),
			"deploy_part:$id:$kind",
			60,
			300
		);
	}

	/**
	 * Maximum raw upload part size (in bytes) whose base64 representation plus SQL overhead fits
	 * safely within MySQL's `max_allowed_packet` limit.
	 */
	public static function maxPacketPartBytes( ?int $max_allowed_packet = null ): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name style.
		$packet = $max_allowed_packet;
		if ( null === $packet ) {
			global $wpdb;
			if ( ! isset( $wpdb ) || $wpdb->dbh instanceof \PDO ) {
				return self::PART_LIMIT;
			}
			$prev = $wpdb->suppress_errors( true );
			try {
				$raw = $wpdb->get_var( 'SELECT @@max_allowed_packet' );
			} finally {
				$wpdb->suppress_errors( $prev );
			}
			$packet = is_numeric( $raw ) ? (int) $raw : 0;
		}
		if ( $packet <= 0 ) {
			return self::PART_LIMIT;
		}
		$headroom = min( 65536, max( 4096, intdiv( $packet, 8 ) ) );
		if ( $packet <= $headroom ) {
			return 0;
		}

		// Base64 expands raw bytes by 4/3; round down to a complete 3-byte group so encoded payload + SQL overhead fit within $packet.
		return min( self::PART_LIMIT, intdiv( $packet - $headroom, 4 ) * 3 );
	}

	/** Ensure the shared DB staging table for multipart deployment uploads exists. */
	private static function parts_table(): string {
		global $wpdb;
		$table = $wpdb->prefix . 'sp__deploy_parts';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is derived from $wpdb->prefix.
		$created = $wpdb->query( "CREATE TABLE IF NOT EXISTS `$table` (`deployment` CHAR(32) NOT NULL, `kind` VARCHAR(16) NOT NULL, `part_index` INT NOT NULL, `total` INT NOT NULL, `sha256` CHAR(64) NOT NULL, `bytes` BIGINT UNSIGNED NOT NULL, `body` LONGTEXT NOT NULL, `expires_at` BIGINT UNSIGNED NOT NULL, PRIMARY KEY (`deployment`, `kind`, `part_index`), KEY `expires_at` (`expires_at`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" );
		if ( false === $created ) {
			$err = '' !== $wpdb->last_error ? $wpdb->last_error : 'database error';
			throw new \RuntimeException( "Cannot prepare SpacePress deployment parts table $table: $err" );
		}

		return $table;
	}

	/** Store one part in `{prefix}sp__deploy_parts`, and with the last one join, check and publish the tree. */
	private static function store( string $root, string $id, array $deployment, string $kind, int $index, int $total, string $sha, string $body ): array {
		global $wpdb;
		$table = self::parts_table();
		$now   = time();
		// Prune expired staging chunks from abandoned uploads.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is derived from $wpdb->prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM `$table` WHERE `expires_at` <= %d", $now ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is derived from $wpdb->prefix.
		$held = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(`bytes`), 0) FROM `$table` WHERE `deployment` = %s AND `kind` = %s AND `part_index` <> %d", $id, $kind, $index ) );
		$size = strlen( $body );
		if ( $held + $size > self::ZIP_LIMIT ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is derived from $wpdb->prefix.
			$wpdb->query( $wpdb->prepare( "DELETE FROM `$table` WHERE `deployment` = %s AND `kind` = %s", $id, $kind ) );
			throw new Refusal( 'sp_invalid', "The $kind tree is larger than a deployment may be.", 413 );
		}
		// Base64-encode binary ZIP chunks into LONGTEXT so neither MySQL utf8mb4 nor SQLite PDO corrupts binary bytes.
		$encoded = base64_encode( $body );
		$expires = $now + HOUR_IN_SECONDS;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is derived from $wpdb->prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM `$table` WHERE `deployment` = %s AND `kind` = %s AND `part_index` = %d", $id, $kind, $index ) );
		$inserted = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is derived from $wpdb->prefix.
				"INSERT INTO `$table` (`deployment`, `kind`, `part_index`, `total`, `sha256`, `bytes`, `body`, `expires_at`) VALUES (%s, %s, %d, %d, %s, %d, %s, %d)",
				$id,
				$kind,
				$index,
				$total,
				$sha,
				$size,
				$encoded,
				$expires
			)
		);
		if ( 1 !== $inserted ) {
			throw new \RuntimeException( 'Cannot store the uploaded part in the database' );
		}
		if ( $index < $total - 1 ) {
			return array(
				'received' => $index,
				'complete' => false,
			);
		}
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hosts can enforce their own execution limit.
			@set_time_limit( 300 );
		}
		$cleanup_parts = true;
		$zip           = rtrim( sys_get_temp_dir(), '/\\' ) . '/sp-deploy-' . $id . '-' . $kind . '-' . bin2hex( random_bytes( 8 ) ) . '.zip';
		try {
			$out = fopen( $zip, 'wb' );
			if ( false === $out ) {
				throw new \RuntimeException( 'Cannot open temporary archive for assembly' );
			}
			$joined = 0;
			try {
				for ( $i = 0; $i < $total; $i++ ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is derived from $wpdb->prefix.
					$chunk_encoded = $wpdb->get_var( $wpdb->prepare( "SELECT `body` FROM `$table` WHERE `deployment` = %s AND `kind` = %s AND `part_index` = %d", $id, $kind, $i ) );
					if ( ! is_string( $chunk_encoded ) ) {
						throw new Refusal( 'sp_invalid', "Part $i of the $kind tree is missing; send it again.", 409 );
					}
					$chunk = base64_decode( $chunk_encoded, true );
					if ( false === $chunk ) {
						throw new Refusal( 'sp_invalid', "Part $i of the $kind tree is corrupted; send it again.", 409 );
					}
					$joined += strlen( $chunk );
					if ( $joined > self::ZIP_LIMIT ) {
						throw new Refusal( 'sp_invalid', "The $kind tree is larger than a deployment may be.", 413 );
					}
					if ( '' !== $chunk && fwrite( $out, $chunk ) !== strlen( $chunk ) ) {
						throw new \RuntimeException( 'Cannot write assembled tree archive' );
					}
				}
			} finally {
				fclose( $out );
			}
			if ( ! hash_equals( $sha, (string) hash_file( 'sha256', $zip ) ) ) {
				throw new Refusal( 'sp_invalid', "The $kind tree did not arrive whole; send it again.", 409 );
			}
			// Archive checksum is verified: keep staged parts on transient lock contention so a retry
			// of the final part can succeed without re-uploading earlier parts; clean up after publication
			// or a confirmed invalid archive.
			$cleanup_parts = false;
			try {
				Site::locked(
					static function () use ( $root, $kind, $deployment, $zip, &$cleanup_parts ): void {
						try {
							Trees::publish( $root, $kind, $deployment['manifest'][ $kind ], $zip );
							$cleanup_parts = true;
						} catch ( \RuntimeException $error ) {
							$cleanup_parts = true;
							throw new Refusal( 'sp_invalid', $error->getMessage(), 422 );
						}
					},
					'deploy',
					self::$publish_lock_wait
				);
			} catch ( LockBusy $busy ) {
				throw new Refusal( 'sp_busy', $busy->getMessage(), 503 );
			}
		} finally {
			Trees::remove( $zip );
			if ( $cleanup_parts ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is derived from $wpdb->prefix.
				$wpdb->query( $wpdb->prepare( "DELETE FROM `$table` WHERE `deployment` = %s AND `kind` = %s", $id, $kind ) );
			}
		}

		return array(
			'received' => $index,
			'complete' => true,
		);
	}

	/** The mounted build must be this deployment's, mounted the way the route needs it. */
	private static function mounted( string $id, array $deployment, string $mode ): void {
		$mounted = Mount::mounted();
		if ( null === $mounted || $mounted['deployment'] !== $id || $mounted['build'] !== $deployment['build'] || $mounted['mode'] !== $mode ) {
			throw new Refusal( 'sp_not_mounted', Mount::error() ?? 'Send this deployment\'s token in X-SpacePress-Deployment, signed in with an application password (spacepress login).', 409 );
		}
	}

	/** What making this build live would run on this site. Reads only; none of the app's code runs. */
	public static function plan( \WP_REST_Request $request ): array {
		$deployment = self::deployment( $request['id'] );
		self::mounted( $request['id'], $deployment, 'inspect' );
		$plan = \SpacePress\Loader\Loader::inspect( (string) Site::root(), $deployment['build'] );

		return array(
			'build'    => $deployment['build'],
			'steps'    => $plan['steps'],
			'refusals' => $plan['refusals'],
			'live'     => Site::live(),
		);
	}

	/**
	 * Install the build (tables, migrations, pages, schedules, seed) and make it the live one.
	 * Supports resumable staged phases via optional `phase` (`prepare`, `finalize`, or default `all`),
	 * offloads heavy seeding to Action Scheduler when available, and runs Store::gc() retaining the
	 * last 5 builds once the new build is live.
	 */
	public static function activate( \WP_REST_Request $request ): array {
		$deployment = self::deployment( $request['id'] );
		self::mounted( $request['id'], $deployment, 'activate' );
		Site::checkCommerce( $deployment['manifest'] );
		$phase = (string) ( $request->get_param( 'phase' ) ?? ( $request->get_json_params()['phase'] ?? 'all' ) );
		if ( ! in_array( $phase, array( 'all', 'prepare', 'finalize' ), true ) ) {
			throw new Refusal( 'sp_invalid', 'Activation phase must be one of: all, prepare, finalize.', 400 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hosts can enforce their own execution limit.
			@set_time_limit( 300 );
		}
		$root  = Site::store();
		$build = $deployment['build'];
		// A build's browser files are made public here, when it goes live, and not when its trees
		// are uploaded: a dry run uploads them too.
		foreach ( array( 'runtime', 'app' ) as $kind ) {
			Trees::mirror( $root, Site::assets(), $kind, $deployment['manifest'][ $kind ] );
		}
		$id = (string) $request['id'];
		try {
			// One deployment installs at a time. The baseline is read again inside the lock: two pushes
			// compiled against the same build can't both install.
			$receipt = Site::locked(
				static function () use ( $root, $build, $deployment, $id, $phase ): array {
					// Recheck admission under the deployment lock so concurrent changes cannot bypass checks.
					self::deployment( $id );
					Site::checkCommerce( $deployment['manifest'] );
					self::current( $deployment['manifest'], $build );
					$init_method = new \ReflectionMethod( \SpacePress\Loader\Loader::class, 'initialize' );
					if ( 'prepare' === $phase && $init_method->getNumberOfParameters() < 3 ) {
						throw new Refusal( 'sp_unsupported', 'This build runtime does not support staged activation phases; activate with phase=all.', 409 );
					}
					$already_prepared = Site::prepared() === $build;
					if ( 'prepare' === $phase && ! $already_prepared ) {
						// Persist the schema reservation BEFORE running migrations so an interruption mid-DDL
						// still blocks competing builds compiled against the old baseline.
						Site::reservePrepared( $build );
					}
					$init_options = array(
						'deferSeed' => true,
						'phase'     => 'prepare' === $phase ? 'migrate' : 'all',
					);
					try {
						$receipt = $init_method->getNumberOfParameters() >= 3
							? \SpacePress\Loader\Loader::initialize( $root, $build, $init_options )
							: \SpacePress\Loader\Loader::initialize( $root, $build );
					} catch ( \SpacePress\Wp\SchemaRefused $refused ) {
						// SchemaRefused is thrown before any DDL executes; release a freshly created reservation.
						if ( 'prepare' === $phase && ! $already_prepared && ! is_file( "$root/ready/$build.progress.json" ) && Site::prepared() === $build ) {
							delete_option( Site::PREPARED );
						}
						throw $refused;
					}
					if ( 'prepare' === $phase ) {
						Site::assertLease( 'deploy' );
						if ( Site::prepared() !== $build ) {
							Site::reservePrepared( $build );
						}

						return $receipt;
					}
					$canSyncPublic = class_exists( \SpacePress\Wp\PublicFiles::class ) && \SpacePress\Wp\Runtime::plugin() !== null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					if ( $canSyncPublic && ! method_exists( \SpacePress\Wp\PublicFiles::class, 'syncSymlinks' ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
						throw new \RuntimeException( 'Active runtime cannot synchronize public files during activation.' );
					}
					Site::makeLive( $build, $deployment['manifest'], 'deploy' );
					if ( $canSyncPublic ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
						\SpacePress\Wp\PublicFiles::syncSymlinks( \SpacePress\Wp\Runtime::plugin() );
					}
					$pending = Site::pending();
					unset( $pending[ $id ] );
					update_option( Site::PENDING, $pending, false );

					return $receipt;
				}
			);
		} catch ( Refusal $refusal ) {
			throw $refusal;
		} catch ( \Throwable $error ) {
			throw new Refusal( 'sp_not_installed', $error->getMessage(), 409, array( 'live' => Site::live() ) );
		}

		if ( 'prepare' === $phase ) {
			return array(
				'phase'      => 'prepare',
				'build'      => $build,
				'live'       => Site::live(),
				'ready'      => Site::ready( $build ),
				'migrations' => $receipt['migrations'] ?? array(),
			);
		}

		// Collect old builds outside Site::locked() so Store::gc()'s own store lock never deadlocks
		// and a GC failure never fails an already-live deployment.
		try {
			self::gc( self::RETAIN_BUILDS );
		} catch ( \Throwable $gc_error ) {
			error_log( '[spacepress] post-activation garbage collection failed: ' . $gc_error->getMessage() );
		}

		return array(
			'live'       => $build,
			'name'       => $deployment['manifest']['name'],
			'migrations' => $receipt['migrations'],
			'seed'       => $receipt['seed'],
			'home'       => untrailingslashit( home_url() ),
		);
	}

	/**
	 * Run Store::gc() retaining the last `$retain` valid builds (plus live, baseline, prepared, and
	 * active pending builds), and prune unreferenced public asset trees on single-site installs.
	 * Serialized under the deployment DB lock (and the store flock once) so retention selection and
	 * deletion are atomic with manifest writes, activation, and rollback.
	 *
	 * @return list<string> removed store and asset paths
	 */
	public static function gc( int $retain = self::RETAIN_BUILDS ): array {
		if ( null === Site::root() ) {
			return array();
		}

		// Hold the site-wide DB deployment lock without pre-acquiring the store flock here so
		// Store::locked() / Store::gc() acquires the local flock at most once in the same order.
		return Site::locked(
			static function () use ( $retain ): array {
				$root = Site::root();
				if ( null === $root ) {
					return array();
				}
				if ( ! class_exists( \SpacePress\Loader\Store::class, false ) ) {
					$live     = Site::live();
					$manifest = null === $live ? null : Site::manifest( $live );
					$loader   = null === $manifest ? null : $root . '/runtime/' . $manifest['runtime'] . '/spacepress-loader.php';
					if ( null === $loader || ! is_file( $loader ) ) {
						return array();
					}
					require_once $loader;
				}
				$gc_method          = new \ReflectionMethod( \SpacePress\Loader\Store::class, 'gc' );
				$supports_prelocked = $gc_method->getNumberOfParameters() >= 4;
				$collect            = static function () use ( $root, $retain, $supports_prelocked ): array {
					$keep = Site::retainedBuilds( $retain );
					if ( array() === $keep ) {
						return array();
					}
					$removed = $supports_prelocked
						? \SpacePress\Loader\Store::gc( $root, $keep, false, true )
						: \SpacePress\Loader\Store::gc( $root, $keep );
					// On multisite, Site::assets() is shared across sites in the network; only prune on single-site.
					if ( ! is_multisite() ) {
						$kept_trees = array(
							'runtime' => array(),
							'app'     => array(),
						);
						foreach ( $keep as $build_id ) {
							$manifest = Site::manifest( $build_id );
							if ( null !== $manifest ) {
								$kept_trees['runtime'][ $manifest['runtime'] ] = true;
								$kept_trees['app'][ $manifest['app'] ]         = true;
							}
						}
						$assets = Site::assets();
						foreach ( array( 'runtime', 'app' ) as $kind ) {
							$dir = "$assets/$kind";
							if ( ! is_dir( $dir ) ) {
								continue;
							}
							foreach ( @scandir( $dir ) ?: array() as $entry ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep the existing falsey fallback.
								if ( Site::validId( $entry ) && ! isset( $kept_trees[ $kind ][ $entry ] ) ) {
									$target = "$dir/$entry";
									Trees::remove( $target );
									$removed[] = $target;
								}
							}
						}
					}

					return $removed;
				};

				return $supports_prelocked
					? \SpacePress\Loader\Store::locked( $root, $collect )
					: $collect();
			},
			'deploy',
			30,
			180,
			false
		);
	}

	/** Make an earlier build live again. It must have been initialized here; nothing is installed. */
	public static function live( \WP_REST_Request $request ): array {
		$build = $request->get_json_params()['build'] ?? null;
		try {
			self::rollback( is_string( $build ) ? $build : '' );
		} catch ( \RuntimeException $error ) {
			throw new Refusal( 'sp_unknown_build', $error->getMessage(), 409 );
		}

		return array( 'live' => $build );
	}

	public static function rollback( string $build ): void {
		// Behind the same lock as a deployment, so neither loses the other's entry in the history.
		Site::locked(
			static function () use ( $build ): void {
				$manifest = Site::manifest( $build );
				if ( null !== $manifest && Legacy::build( $manifest ) ) {
					throw new \RuntimeException( 'This build was made by a pre-release SpacePress, which this plugin cannot run. Push the project again.' );
				}
				if ( Site::prepared() === $build ) {
					throw new \RuntimeException( "Build $build has prepared migrations awaiting finalization and must be finalized through deployment activation, not rollback." );
				}
				if ( null === $manifest || ! Site::complete( $manifest ) || ! Site::ready( $build ) ) {
					throw new \RuntimeException( 'Only a build that was live on this site before can be made live again.' );
				}
				Site::checkCommerce( $manifest );
				$root = (string) Site::root();
				foreach ( array( 'runtime', 'app' ) as $kind ) {
					Trees::mirror( $root, Site::assets(), $kind, $manifest[ $kind ] );
				}
				$canSyncPublic = class_exists( \SpacePress\Wp\PublicFiles::class ) && class_exists( \SpacePress\Schema::class ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				if ( $canSyncPublic && ! method_exists( \SpacePress\Wp\PublicFiles::class, 'syncSymlinksForDir' ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					throw new \RuntimeException( 'Active runtime cannot synchronize public files during rollback.' );
				}
				Site::makeLive( $build, $manifest, 'rollback' );
				if ( $canSyncPublic ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					$appDir     = $root . '/app/' . $manifest['app'] . '/plugins/spacepress-app-' . $manifest['name']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					$schemaFile = $appDir . '/sp/app/schema.php'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					if ( is_file( $schemaFile ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
						$assetsPublic = Site::assets() . '/app/' . $manifest['app'] . '/plugins/spacepress-app-' . $manifest['name'] . '/public'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
						\SpacePress\Wp\PublicFiles::syncSymlinksForDir( $appDir, $assetsPublic, \SpacePress\Schema::load( $schemaFile ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					}
				}
			}
		);
	}
}

/** A deploy request the site refuses, as a REST error with a status. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep the existing autoload and declaration layout.
final class Refusal extends \RuntimeException {

	public function __construct( public readonly string $problem, string $message, public readonly int $status, public readonly array $detail = array() ) {
		parent::__construct( $message );
	}
}
