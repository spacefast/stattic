<?php

declare(strict_types=1);

namespace SpacePress\Wp;

use SpacePress\Media\FileStorage;
use SpacePress\Media\Files;

/**
 * Private files on WordPress: app-scoped rows in `{prefix}sp__files`, bytes in S3 or
 * local `uploads/spacepress-private/<app>/<bucket>/<uuid>`, denied by `.htaccess`.
 *
 * Nothing guarantees the web server reads `.htaccess` (nginx ignores it), so the runtime proves it:
 * on activation and daily on admin_init it writes a probe file and fetches its direct URL. Anything
 * but a refusal sets `sp_runtime_private_ok` false, and uploads answer 503 until a probe passes.
 */
final class WpFiles implements FileStorage {

	public const SECRET    = 'sp_runtime_secret';
	public const OK        = 'sp_runtime_private_ok';
	public const CHECKED   = 'sp_runtime_private_checked';
	private const DIR      = 'spacepress-private';
	private const HTACCESS = "# SpacePress private files: served only through signed download URLs.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";

	public function __construct( private readonly Connection $db, private readonly string $app ) {
	}

	/**
	 * Activation of any SpacePress plugin, and the runtime's table install/upgrade, write the deny rules,
	 * create the secret and probe; admin_init re-probes daily without rewriting anything, so a
	 * removed `.htaccess` is noticed, not hidden.
	 */
	public static function boot(): void {
		add_action( 'activated_plugin', static fn ( string $plugin ) => str_starts_with( $plugin, 'spacepress-' ) ? self::install() : null );
		// Sites upgraded in place (no reactivation) install protection when the runtime adds the table.
		add_action( 'sp_runtime_tables_installed', array( self::class, 'install' ) );
		// The daily re-probe: on wp-admin for a plugin-installed site; a managed build writes nothing on
		// a request, so its jobs maintenance (an existing schedule) runs it instead.
		add_action( 'admin_init', static fn () => Runtime::managed() ? null : self::recheck() );
		add_action( Jobs\ActionSchedulerQueue::MAINTAIN, static fn () => Runtime::managed() ? self::recheck() : null );
		// Editor saves (wp-admin and core REST `acf`) bypass the API pipeline: check file ids there too.
		// Top-level file fields are SCF numbers; nested ones are reached through their top-level
		// group/repeater/flexible_content field (SCF validates REST values per top-level field).
		foreach ( array( 'number', 'group', 'repeater', 'flexible_content' ) as $type ) {
			add_filter( "acf/validate_value/type=$type", static fn ( $valid, $value, $field ) => self::validate_editor( $valid, $value, $field, false ), 30, 3 );
			add_filter( "acf/validate_rest_value/type=$type", static fn ( $valid, $value, $field ) => self::validate_editor( $valid, $value, $field, true ), 30, 3 );
		}
	}

	/** Every file id in an editor value (top-level or nested) must name a file in its bucket. */
	private static function validate_editor( mixed $valid, mixed $value, mixed $field, bool $rest ): mixed {
		$def = is_array( $field ) ? ( $field['spacepress'] ?? null ) : null;
		if ( ( true !== $valid && 1 !== $valid ) || ! is_array( $def ) || empty( $field['sp_top'] ) || null === $value || '' === $value ) {
			return $valid;
		}
		if ( ! in_array( $def['type'], array( 'file', 'group', 'repeater', 'blocks' ), true ) ) {
			return $valid;
		}
		try {
			$refs = Files::refs( $def, Scf::fromScf( $def, $value, (string) $field['key'] ), '' );
		} catch ( \Throwable ) {
			return $valid; // shape errors are Scf's to report
		}
		if ( array() === $refs ) {
			return $valid;
		}
		Runtime::plugin()?->app(); // editor saves run before any First request has booted the app
		foreach ( $refs as [$id, $bucket] ) {
			if ( ( $message = Files::missing( $id, $bucket ) ) !== null ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure -- Keep the assignment and its test together.
				return $rest ? new \WP_Error( 'rest_invalid_param', $message, array( 'status' => 400 ) ) : $message;
			}
		}

		return $valid;
	}

	/** The secret, and with local storage the deny rules and a probe: activation, and a managed build's initialize. */
	public static function install(): void {
		// A pre-release site's private root is decided by its move ({@see BrandUpgrade::privateDir()}):
		// nothing is written under either name before it.
		if ( BrandUpgrade::pending() ) {
			return;
		}
		self::ensureSecret();
		if ( ! Uploads::active() ) {
			self::protect();
			self::probe();
		}
	}

	/** Probe again when the last probe is a day old. */
	private static function recheck(): void {
		// Nothing under either private root before a pre-release site's move decides which it keeps.
		if ( BrandUpgrade::pending() ) {
			return;
		}
		if ( ! Uploads::active() && (int) get_option( self::CHECKED, 0 ) < time() - DAY_IN_SECONDS ) {
			self::probe();
		}
	}

	/** The runtime secret, created once (activation, or first use). */
	public static function ensureSecret(): string {
		$secret = get_option( self::SECRET );
		if ( ! is_string( $secret ) || strlen( $secret ) !== 64 ) {
			$secret = bin2hex( random_bytes( 32 ) );
			update_option( self::SECRET, $secret, false );
		}

		return $secret;
	}

	/** `WP_CONTENT_DIR/uploads/spacepress-private` exactly, whatever the media upload directory is. */
	public static function root(): string {
		return WP_CONTENT_DIR . '/uploads/' . self::dir();
	}

	/**
	 * The private root's directory under uploads: a site installed by a pre-release build keeps the
	 * one it has ({@see BrandUpgrade::privateDir()}): its files stay at the URL and under the deny
	 * rules they have always had.
	 */
	private static function dir(): string {
		return BrandUpgrade::privateDir() ?? self::DIR;
	}

	/** Write the deny rules (and an empty index) into the private root. */
	public static function protect(): void {
		$root = self::root();
		if ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) {
			throw new \RuntimeException( "Cannot create $root" );
		}
		// The runtime's rules where it made the directory. A pre-release site's kept root has the rules
		// its owner and server already rely on: a different `.htaccess` there is theirs and stays
		// (the probe tells whether the directory is denied).
		if ( BrandUpgrade::privateDir() === null ? @file_get_contents( "$root/.htaccess" ) !== self::HTACCESS : ! file_exists( "$root/.htaccess" ) && ! is_link( "$root/.htaccess" ) ) {
			file_put_contents( "$root/.htaccess", self::HTACCESS );
		}
		if ( ! is_file( "$root/index.php" ) ) {
			file_put_contents( "$root/index.php", "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Fetch a probe file through the web server. Only a 401/403/404 counts as protected; a 200,
	 * another status or a failed request leaves uploads closed. Returns the stored verdict.
	 */
	public static function probe(): bool {
		if ( ! is_dir( self::root() ) && ! wp_mkdir_p( self::root() ) ) {
			update_option( self::OK, '0', true );

			return false;
		}
		$name = 'probe-' . bin2hex( random_bytes( 8 ) ) . '.txt';
		$file = self::root() . '/' . $name;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The write probe checks the return value and reports failure itself.
		if ( @file_put_contents( $file, 'first' ) !== 5 ) {
			// No probe file means no proof: a 404 for a missing file says nothing about the web server.
			update_option( self::OK, '0', true );
			update_option( self::CHECKED, time(), false );

			return false;
		}
		try {
			$url      = self::url( $name );
			$response = wp_remote_get(
				self::loopback( $url ),
				array(
					'timeout'     => 5,
					'redirection' => 0,
					'sslverify'   => false,
				)
			);
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$ok       = in_array( $code, array( 401, 403, 404 ), true );
		} finally {
			@unlink( $file );
		}
		update_option( self::OK, $ok ? '1' : '0', true );
		update_option( self::CHECKED, time(), false );

		return $ok;
	}

	/** Direct URL of a path below the private root. */
	public static function url( string $rel ): string {
		return content_url( 'uploads/' . self::dir() . '/' . $rel );
	}

	/** `sp_private_probe_url` lets a host route the probe (e.g. a container's internal name). */
	private static function loopback( string $url ): string {
		return (string) apply_filters( 'sp_private_probe_url', $url );
	}

	public function secret(): string {
		return self::ensureSecret();
	}

	public function unavailable(): ?string {
		if ( Uploads::active() ) {
			Uploads::store();
			return null;
		}
		if ( get_option( self::OK ) === '1' ) {
			return null;
		}

		return 'private files are reachable at ' . self::url( '' ) . '; deny ' . (string) wp_parse_url( self::url( '' ), PHP_URL_PATH ) . ' in your web server config';
	}

	public function store( string $tmpPath, string $rel ): void { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( Uploads::active() ) {
			$key = Uploads::fileKey( $rel );
			Uploads::store()->put( $key, $tmpPath, ( new \finfo( FILEINFO_MIME_TYPE ) )->file( $tmpPath ) ?: 'application/octet-stream' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, Universal.Operators.DisallowShortTernary.Found -- Preserve the existing PHP variable name. Keep the existing falsey fallback.
			$this->db->onRollback( static fn () => Uploads::discard( $key ) );
			@unlink( $tmpPath ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			return;
		}
		self::protect();
		$dest = $this->absolute( $rel );
		if ( ! is_dir( dirname( $dest ) ) && ! wp_mkdir_p( dirname( $dest ) ) ) {
			throw new \RuntimeException( 'Cannot create the private files directory' );
		}
		if ( ! ( is_uploaded_file( $tmpPath ) ? move_uploaded_file( $tmpPath, $dest ) : rename( $tmpPath, $dest ) ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			throw new \RuntimeException( 'Cannot store the uploaded file' );
		}
		$this->db->onRollback( static fn () => @unlink( $dest ) );
	}

	public function insert( array $row ): int {
		if ( Uploads::active() ) {
			$row['path'] = 's3:' . Uploads::fileKey( $row['path'] );
		}
		$this->db->run(
			'INSERT INTO `' . $this->table() . '` (`app`, `bucket`, `filename`, `mime`, `size`, `path`, `ownerId`, `createdAt`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
			array( $this->app, $row['bucket'], $row['filename'], $row['mime'], $row['size'], $row['path'], $row['ownerId'], $row['createdAt'] ),
		);

		$id = $this->db->insertId();
		$this->db->run( 'INSERT INTO `' . $this->state_table() . '` (`id`, `sha256`) VALUES (?, ?)', array( $id, $row['sha256'] ) );

		return $id;
	}

	public function getMany( array $ids, bool $including_retired = false ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		// Rows belong to one app: another app on the same site (or a replaced one) never resolves them.
		$visible = $including_retired ? '' : ' AND (s.retired = 0 OR s.retired IS NULL)';
		$sql     = 'SELECT f.*, s.sha256, s.retired FROM `' . $this->table() . '` f LEFT JOIN `' . $this->state_table() . '` s ON s.id = f.id WHERE f.app = ? AND f.id IN (' . implode( ', ', array_fill( 0, count( $ids ), '?' ) ) . ')' . $visible;
		foreach ( $this->db->run( $sql, array( $this->app, ...$ids ) ) as $r ) {
			$out[ (int) $r['id'] ] = Files::normalizeRow( $r ) + array( 'retired' => (bool) $r['retired'] );
		}

		return $out;
	}

	public function set_retired( int $id, bool $retired ): void {
		// Rows uploaded before digest tracking acquire a state row on their first unlink.
		$this->db->run( 'INSERT INTO `' . $this->state_table() . '` (`id`, `retired`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `retired` = VALUES(`retired`)', array( $id, (int) $retired ) );
	}

	public function intact( array $row ): bool {
		if ( str_starts_with( $row['path'], 's3:' ) ) {
			if ( ! Uploads::active() ) {
				throw \SpacePress\Media\S3::unavailable();
			}
			return Uploads::store()->intact( substr( $row['path'], 3 ), $row['size'], $row['sha256'] );
		}
		$path = $this->absolute( $row['path'] );
		return is_readable( $path ) && is_file( $path ) && filesize( $path ) === $row['size']
			&& ( null === $row['sha256'] || hash_file( 'sha256', $path ) === $row['sha256'] );
	}

	private function state_table(): string {
		return $this->db->prefix() . 'sp__file_state';
	}

	private function absolute( string $rel ): string {
		return self::root() . '/' . BrandUpgrade::privateApp( $this->app ) . '/' . $rel;
	}

	public function stream( string $rel ): \Closure {
		if ( str_starts_with( $rel, 's3:' ) ) {
			if ( ! Uploads::active() ) {
				throw \SpacePress\Media\S3::unavailable();
			}
			return Uploads::store()->stream( substr( $rel, 3 ) );
		}
		if ( Uploads::active() ) {
			throw new \SpacePress\HttpError( 503, 'uploads_migration_required', 'This file must be migrated before enabling S3 uploads' );
		}
		$path = $this->absolute( $rel );
		if ( ! is_file( $path ) ) {
			throw \SpacePress\HttpError::notFound( 'No such file' );
		}
		return static function () use ( $path ): void {
			$in = fopen( $path, 'rb' );
			if ( false !== $in ) {
				fpassthru( $in );
				fclose( $in );
			}
		};
	}

	public function apiUrl( string $route ): string {
		return Facade::url( $route );
	}

	public function describe(): array {
		if ( Uploads::active() ) {
			return array(
				'backend'   => 's3',
				'protected' => true,
				'checkedAt' => null,
			);
		}
		return array(
			'protected' => get_option( self::OK ) === '1',
			'checkedAt' => (int) get_option( self::CHECKED, 0 ) ?: null, // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep the existing falsey fallback.
		);
	}

	private function table(): string {
		return $this->db->prefix() . 'sp__files';
	}
}
