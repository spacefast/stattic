<?php
/**
 * SpacePress build loader. One standalone file, shipped as <store>/runtime/<revision>/spacepress-loader.php.
 *
 * The host requires it and calls SpacePress\Loader\Loader::load() before WordPress initializes, with the
 * build ID it selected for this request. It never compiles: builds come from compile_to_store and
 * are immutable once written. Only the host collects builds (Store::gc).
 *
 * License: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace SpacePress\Loader;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( Store::class, false ) ) {

	/** Reads and collects `<root>/{runtime,app,build,ready}`; the same layout and lock as the compiler. */
	final class Store {

		public const FORMAT = 'spacepress.build.v1';

		public static function validId( mixed $id ): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
			return is_string( $id ) && preg_match( '/\A[0-9a-f]{64}\z/D', $id ) === 1;
		}

		/** The build's manifest, refused unless its bytes still hash to its ID. */
		public static function manifest( string $root, string $build ): array {
			if ( ! self::validId( $build ) ) {
				throw new \InvalidArgumentException( 'Invalid SpacePress build ID' );
			}
			$bytes = @file_get_contents( $root . '/build/' . $build . '.json' );
			if ( ! is_string( $bytes ) ) {
				throw new \RuntimeException( "Unknown SpacePress build $build" );
			}
			if ( ! hash_equals( $build, hash( 'sha256', $bytes ) ) ) {
				throw new \RuntimeException( "SpacePress build $build does not match its ID" );
			}
			$manifest = json_decode( $bytes, true, 16, JSON_THROW_ON_ERROR );
			if ( ! is_array( $manifest ) || ( $manifest['format'] ?? null ) !== self::FORMAT
			|| ! is_string( $manifest['name'] ?? null ) || preg_match( '/\A[a-z0-9-]+\z/D', $manifest['name'] ) !== 1
			|| ! self::validId( $manifest['runtime'] ?? null ) || ! self::validId( $manifest['app'] ?? null )
			|| ! is_bool( $manifest['identity'] ?? null ) || ! is_bool( $manifest['admin'] ?? null )
			|| ! ( ! array_key_exists( 'sealed', $manifest ) || ( is_array( $manifest['sealed'] ) && array_is_list( $manifest['sealed'] )
				&& array_filter( $manifest['sealed'], static fn ( $s ): bool => ! is_string( $s ) || preg_match( '/\A[a-z0-9._-]+\z/D', $s ) !== 1 ) === array() ) ) ) {
				throw new \RuntimeException( "Invalid SpacePress build manifest $build" );
			}
			return $manifest;
		}

		/** The initialization receipt, or null while the build has not initialized on this site. */
		public static function receipt( string $root, string $build ): ?array {
			if ( ! self::validId( $build ) || ! is_file( $root . '/ready/' . $build . '.json' ) ) {
				return null;
			}
			$receipt = json_decode( (string) file_get_contents( $root . '/ready/' . $build . '.json' ), true, 64, JSON_THROW_ON_ERROR );
			return is_array( $receipt ) ? $receipt : null;
		}

		/** Write a small file by rename so readers see the old bytes or the new ones. */
		public static function writeJson( string $root, string $relative, array $value ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
			self::directories( $root );
			$staged = self::staging( $root, 'json' );
			if ( file_put_contents( $staged, json_encode( $value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" ) === false
			|| ! rename( $staged, $root . '/' . $relative ) ) {
				@unlink( $staged );
				throw new \RuntimeException( "Cannot write $relative in the SpacePress build store" );
			}
		}

		/**
		 * Keep exactly the given builds; delete every other build manifest and ready marker, and every
		 * runtime and app directory no kept build references. The store never chooses what to keep: the
		 * host passes the builds of every version it still serves, including candidates it is finalizing.
		 *
		 * @param list<string> $keep
		 * @return list<string> removed paths
		 */
		public static function gc( string $root, array $keep, bool $dry = false ): array {
			return self::locked(
				$root,
				static function () use ( $root, $keep, $dry ): array {
					$kept = array();
					foreach ( $keep as $id ) {
						$kept[ (string) $id ] = true;
					}
					$live = array(
						'build'   => $kept,
						'ready'   => $kept,
						'runtime' => array(),
						'app'     => array(),
					);
					foreach ( array_keys( $kept ) as $id ) {
						// An unknown kept ID is a caller mistake; collecting around it could delete a live build.
						$manifest                                = self::manifest( $root, (string) $id );
						$live['runtime'][ $manifest['runtime'] ] = true;
						$live['app'][ $manifest['app'] ]         = true;
					}
					$doomed = array();
					foreach ( $live as $dir => $names ) {
						$entries = @scandir( $root . '/' . $dir ) ?: array(); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep the existing falsey fallback.
						sort( $entries, SORT_STRING );
						foreach ( $entries as $name ) {
							$id = str_ends_with( $name, '.json' ) ? substr( $name, 0, -5 ) : $name;
							if ( self::validId( $id ) && ! isset( $names[ $id ] ) ) {
								$doomed[] = $root . '/' . $dir . '/' . $name;
							}
						}
					}
					if ( ! $dry ) {
						foreach ( $doomed as $path ) {
							// Out of the store first: a reader sees the whole tree or none of it.
							$trash = self::staging( $root, 'gc' );
							if ( ! rename( $path, $trash ) ) {
								throw new \RuntimeException( "Cannot collect $path" );
							}
							self::remove( $trash );
						}
						// Staging left by an interrupted writer; every live writer holds this lock.
						foreach ( @scandir( $root . '/.tmp' ) ?: array() as $name ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep the existing falsey fallback.
							if ( '.' !== $name && '..' !== $name ) {
								self::remove( $root . '/.tmp/' . $name );
							}
						}
					}
					return $doomed;
				}
			);
		}

		/** Run $fn holding flock(<root>/.lock), the compiler's writer lock. */
		public static function locked( string $root, callable $fn ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
			self::directories( $root );
			$handle = fopen( $root . '/.lock', 'c' );
			if ( false === $handle || ! flock( $handle, LOCK_EX ) ) {
				throw new \RuntimeException( 'Cannot lock the SpacePress build store' );
			}
			try {
				return $fn();
			} finally {
				flock( $handle, LOCK_UN );
				fclose( $handle );
			}
		}

		private static function directories( string $root ): void {
			foreach ( array( 'runtime', 'app', 'build', 'ready', '.tmp' ) as $dir ) {
				if ( ! is_dir( $root . '/' . $dir ) && ! @mkdir( $root . '/' . $dir, 0755, true ) && ! is_dir( $root . '/' . $dir ) ) {
					throw new \RuntimeException( "Cannot create the SpacePress build store at $root" );
				}
			}
		}

		private static function staging( string $root, string $purpose ): string {
			return $root . '/.tmp/' . $purpose . '-' . getmypid() . '-' . bin2hex( random_bytes( 8 ) );
		}

		private static function remove( string $path ): void {
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				foreach ( scandir( $path ) ?: array() as $name ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep the existing falsey fallback.
					if ( '.' !== $name && '..' !== $name ) {
						self::remove( $path . '/' . $name );
					}
				}
				rmdir( $path );
			} elseif ( file_exists( $path ) || is_link( $path ) ) {
				unlink( $path );
			}
		}
	}

	/** Mounts exactly one build per request, then initializes it once per site. */
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep the existing autoload and declaration layout.
	final class Loader {

		/** Plugins a sealed site never runs ({@see \SpacePress\Wp\Sealed::DENIED}, the compiler's `SEALED_DENIED`). */
		public const SEALED_DENIED = array( 'vip-block-data-api', 'vip-decoupled-bundle' );

		private static ?array $loaded              = null;
		private static ?\SpacePress\Schema $schema = null;

		/**
		 * Select and prepare one build before plugins_loaded; it mounts at plugins_loaded priority 1.
		 *
		 * Options: `variables` (array<string,string>: the app's only runtime variables; missing means none),
		 * `users` (load spacepress-identity
		 * even without an auth collection), `beforeIdentity` (callable run just before spacepress-identity loads),
		 * `url` (the public base URL of `$root`, for plugin asset URLs), `inspect` (mount it to inspect, not
		 * to serve: the app's compiled WordPress hooks are not registered, so nothing of the app's own code
		 * runs; see {@see inspect()}), `preview` (bool: this request serves a preview binding, which runs on
		 * its own database; the seed then queues no webhooks or mail; see {@see \SpacePress\Preview}).
		 */
		public static function load( string $root, string $build, array $options = array() ): void {
			$root = rtrim( $root, '/' );
			if ( null !== self::$loaded ) {
				if ( self::$loaded['root'] === $root && self::$loaded['build'] === $build ) {
					return;
				}
				throw new \RuntimeException( 'Only one SpacePress build may load in a request' );
			}
			if ( class_exists( \SpacePress\Wp\Runtime::class, false ) ) {
				throw new \RuntimeException( 'A site-wide SpacePress runtime is already loaded; only one SpacePress app can be active' );
			}
			if ( did_action( 'init' ) > 0 ) {
				throw new \RuntimeException( 'Load a SpacePress build before WordPress initializes' );
			}
			$variables = $options['variables'] ?? array();
			if ( ! is_array( $variables ) ) {
				throw new \InvalidArgumentException( 'Runtime variables must map names to strings' );
			}
			$preview = array_key_exists( 'preview', $options ) ? $options['preview'] : false;
			if ( ! is_bool( $preview ) ) {
				throw new \InvalidArgumentException( 'preview must be true or false' );
			}
			$before = $options['beforeIdentity'] ?? null;
			if ( null !== $before && ! is_callable( $before ) ) {
				throw new \InvalidArgumentException( 'beforeIdentity must be callable' );
			}
			$manifest = Store::manifest( $root, $build );
			$runtime  = $root . '/runtime/' . $manifest['runtime'];
			$app      = $root . '/app/' . $manifest['app'] . '/plugins/spacepress-app-' . $manifest['name'];
			if ( ! is_file( $runtime . '/spacepress-runtime/sp/bootstrap.php' ) || ! is_file( $app . '/sp/app/schema.php' ) ) {
				throw new \RuntimeException( "SpacePress build $build is incomplete" );
			}
			self::$loaded = array(
				'root'      => $root,
				'build'     => $build,
				'manifest'  => $manifest,
				'inspect'   => ! empty( $options['inspect'] ),
				'assetsDir' => is_string( $options['assetsDir'] ?? null ) && '' !== $options['assetsDir'] ? rtrim( $options['assetsDir'], '/\\' ) : null,
				'preview'   => $preview,
			);
			// Restrict lookup before feature registration, schema loading, or app boot.
			require_once $runtime . '/spacepress-runtime/sp/Env.php';
			\SpacePress\Env::isolate( $variables );
			require_once $runtime . '/spacepress-runtime/sp/bootstrap.php';
			// A build compiled before the switch has no Preview class; it seeds as
			// production does, as it always has.
			if ( class_exists( \SpacePress\Preview::class ) ) {
				\SpacePress\Preview::bind( $preview );
			}
			self::$schema = \SpacePress\Schema::load( $app . '/sp/app/schema.php' );
			if ( self::$schema->commerce() !== null ) {
				require_once $runtime . '/spacepress-commerce.php';
			}
			$identity                 = ! empty( $options['users'] ) || ( self::$schema->auth()['collection'] ?? null ) !== null;
			self::$loaded['identity'] = $identity;
			$url                      = $options['url'] ?? null;
			if ( is_string( $url ) && '' !== $url ) {
				self::mapUrls( $root, rtrim( $url, '/' ) );
			}
			$mount = static function () use ( $runtime, $app, $manifest, $variables, $identity, $before ): void {
				if ( $identity ) {
					if ( null !== $before ) {
						$before();
					}
					require_once $runtime . '/spacepress-identity/spacepress-identity.php';
				}
				// A runtime schema reads site options, including filters registered while WordPress boots.
				$schema = self::schema();
				\SpacePress\Wp\Runtime::mount( $runtime . '/spacepress-runtime/spacepress-runtime.php', $app, $variables, method_exists( $schema, 'runtimeSchema' ) && $schema->runtimeSchema() === null ? $schema : null );
				if ( $manifest['admin'] ) {
					require_once $runtime . '/spacepress-admin/spacepress-admin.php';
				}
			};
			if ( doing_action( 'plugins_loaded' ) || did_action( 'plugins_loaded' ) > 0 ) {
				$mount();
			} else {
				add_action( 'plugins_loaded', $mount, 1 );
			}
		}

		/**
		 * A sealed build's plugin allow-list (`sealed: true` in its config), by directory slug, or null
		 * when the build isn't sealed. A host enforces it before any plugin loads (docs/sealed.md): it
		 * filters what WordPress reads as its active plugins ({@see allowedPlugins()}), and ships only its
		 * own must-use plugins and drop-ins. SpacePress never enforces it itself.
		 *
		 * @return ?list<string>
		 */
		public static function sealed( string $root, string $build ): ?array {
			$manifest = Store::manifest( rtrim( $root, '/' ), $build );

			return isset( $manifest['sealed'] ) ? $manifest['sealed'] : null;
		}

		/**
		 * The entries of `active_plugins` (or the keys of the network's `active_sitewide_plugins`) a sealed
		 * build lets load: a listed plugin's main file, `<slug>/<file>.php`. Anything else is left out: a
		 * single file in the plugins directory, a file deeper inside a plugin, a path with `..`.
		 *
		 * For a host's own early code, where `add_filter()` exists and WordPress hasn't read its plugin
		 * list yet: a must-use plugin of the host's, or its `sunrise.php`. Filter with
		 * `option_active_plugins`, which changes what loads in this request, and pair it with
		 * {@see keepUnlisted()}: WordPress writes the option back from the filtered value when a plugin is
		 * next activated or deactivated, which would otherwise drop the unlisted entries from storage.
		 *
		 * @param list<string> $active
		 * @param list<string> $allowed
		 * @return list<string>
		 */
		public static function allowedPlugins( array $active, array $allowed ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
			// Never a plugin that serves stored content around SpacePress's read rules, even if a list names it.
			$allowed = array_diff_key( array_fill_keys( $allowed, true ), array_fill_keys( self::SEALED_DENIED, true ) );

			return array_values(
				array_filter(
					$active,
					static function ( $plugin ) use ( $allowed ): bool {
						return is_string( $plugin ) && preg_match( '#\A([^/]+)/[^/]+\.php\z#D', $plugin, $m ) === 1
						&& '..' !== $m[1] && '.' !== $m[1] && isset( $allowed[ $m[1] ] );
					}
				)
			);
		}

		/**
		 * The value to store for `active_plugins` when WordPress writes it while a host filters reads with
		 * {@see allowedPlugins()}: the new value plus the stored entries the filter hid, so sealing a site
		 * never removes a plugin from its stored list. For `pre_update_option_active_plugins`, with the
		 * stored value read around the filter (`$wpdb`, or `get_option` with the filter removed).
		 *
		 * @param list<string> $new what WordPress is about to store
		 * @param list<string> $stored what is stored now, unfiltered
		 * @param list<string> $allowed
		 * @return list<string>
		 */
		public static function keepUnlisted( array $new, array $stored, array $allowed ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- Preserve the existing PHP method name. Preserve the existing PHP parameter name.
			$hidden = array_values( array_diff( array_filter( $stored, 'is_string' ), self::allowedPlugins( $stored, $allowed ) ) );
			$kept   = array_values( array_unique( array_merge( array_values( array_filter( $new, 'is_string' ) ), $hidden ) ) );
			sort( $kept );

			return $kept;
		}

		/** The loaded build's schema; available as soon as load() returns. */
		public static function schema(): \SpacePress\Schema {
			if ( null === self::$schema ) {
				throw new \LogicException( 'Load a SpacePress build first' );
			}
			return self::$schema;
		}

		/** Whether this request mounted its build to inspect it (`inspect` in {@see load()}). */
		public static function inspecting(): bool {
			return ( self::$loaded['inspect'] ?? false ) === true;
		}

		/** `{root, build, manifest, identity, inspect, preview}` of this request's build, or null. */
		public static function loaded(): ?array {
			return self::$loaded;
		}

		/**
		 * Prepare this site for the loaded build: system tables and the app's pending migrations (forward
		 * only), identity maintenance, the content seed, then the ready marker. Replaces activation hooks.
		 * A build that is already ready returns its stored receipt and changes nothing.
		 *
		 * @return array{migrations: list<string>, seed: ?array}
		 */
		public static function initialize( string $root, string $build ): array {
			$root = rtrim( $root, '/' );
			if ( null === self::$loaded || self::$loaded['root'] !== $root || self::$loaded['build'] !== $build ) {
				throw new \LogicException( 'Load this SpacePress build before initializing it' );
			}
			if ( self::$loaded['inspect'] ) {
				throw new \LogicException( 'A build mounted to inspect is not initialized: load it again without `inspect`' );
			}
			$receipt = Store::receipt( $root, $build );
			if ( null !== $receipt ) {
				return array(
					'migrations' => $receipt['migrations'] ?? array(),
					'seed'       => $receipt['seed'] ?? null,
				);
			}
			if ( ! class_exists( \SpacePress\Wp\Runtime::class, false ) || ! \SpacePress\Wp\Runtime::managed() || \SpacePress\Wp\Runtime::plugin() === null ) {
				throw new \RuntimeException( 'The SpacePress build did not mount; WordPress must reach plugins_loaded first' );
			}
			// Storage under the pre-release name moves before identity or the app read it.
			\SpacePress\Wp\BrandUpgrade::ensure( \SpacePress\Wp\Runtime::plugin()->schema );
			// Identity's tables first: the app's migration provisions its guest role and client in them.
			if ( self::$loaded['identity'] ) {
				\SpacePress\Identity\Plugin::install();
			}
			$migrations = \SpacePress\Wp\Runtime::initialize();
			if ( self::$loaded['identity'] && ! wp_next_scheduled( 'sp_identity_maintenance' ) ) {
				$scheduled = wp_schedule_event( time() + 60, 'hourly', 'sp_identity_maintenance', array(), true );
				if ( true !== $scheduled ) {
					throw new \RuntimeException( 'Cannot schedule SpacePress identity maintenance' );
				}
			}
			$seed   = $root . '/app/' . self::$loaded['manifest']['app'] . '/seed';
			$counts = null;
			if ( is_dir( $seed ) ) {
				$plugin = \SpacePress\Wp\Runtime::plugin();
				$run    = new \ReflectionMethod( \SpacePress\Sync\Seed::class, 'run' );
				if ( $run->getNumberOfParameters() < 5 ) {
					$counts = \SpacePress\Wp\Migrator::locked(
						$plugin->connection(),
						'seed',
						static function () use ( $plugin, $seed ): array {
							// An older runtime writes records without updating receipts.
							delete_option( 'sp_' . $plugin->schema->name() . '_seed_collections' );
							return \SpacePress\Sync\Seed::run( $plugin, $seed );
						}
					);
				} else {
					$counts = \SpacePress\Sync\Seed::run( $plugin, $seed, false, null, true, self::$loaded['manifest']['runtime'] );
				}
			}
			$result = array(
				'migrations' => array_values( $migrations ),
				'seed'       => $counts,
			);
			Store::writeJson(
				$root,
				'ready/' . $build . '.json',
				array(
					'build'         => $build,
					'initializedAt' => gmdate( 'c' ),
				) + $result
			);
			return $result;
		}

		/**
		 * What {@see initialize()} would run for the loaded build on this site, computed without
		 * writing anything ({@see \SpacePress\Wp\Runtime::inspect()}). `$drops` are the `--drop` confirmations
		 * the schema check would take.
		 *
		 * @param array<string, int> $drops
		 */
		public static function inspect( string $root, string $build, array $drops = array() ): array {
			$root = rtrim( $root, '/' );
			if ( null === self::$loaded || self::$loaded['root'] !== $root || self::$loaded['build'] !== $build ) {
				throw new \LogicException( 'Load this SpacePress build before inspecting it' );
			}
			if ( ! class_exists( \SpacePress\Wp\Runtime::class, false ) || ! \SpacePress\Wp\Runtime::managed() || \SpacePress\Wp\Runtime::plugin() === null ) {
				throw new \RuntimeException( 'The SpacePress build did not mount; WordPress must reach plugins_loaded first' );
			}
			$seed = $root . '/app/' . self::$loaded['manifest']['app'] . '/seed';

			return array(
				'build'    => $build,
				'manifest' => self::$loaded['manifest'],
				'seed'     => is_dir( $seed ),
			) + \SpacePress\Wp\Runtime::inspect( $drops );
		}

		/** plugins_url() for files under the store, which lives outside WP_PLUGIN_DIR. */
		private static function mapUrls( string $root, string $url ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
			$prefix = wp_normalize_path( $root ) . '/';
			add_filter(
				'plugins_url',
				static function ( string $result, string $path, string $plugin ) use ( $prefix, $url ): string {
					$plugin = wp_normalize_path( $plugin );
					if ( ! str_starts_with( $plugin, $prefix ) ) {
						return $result;
					}
					$dir = dirname( substr( $plugin, strlen( $prefix ) ) );
					return $url . '/' . $dir . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
				},
				10,
				3
			);
		}
	}

}
