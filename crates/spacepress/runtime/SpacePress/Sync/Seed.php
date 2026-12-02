<?php

declare(strict_types=1);

namespace SpacePress\Sync;

use SpacePress\App;
use SpacePress\HttpError;
use SpacePress\Js;
use SpacePress\JsError;
use SpacePress\Seam;
use SpacePress\Wp\LockBusy;
use SpacePress\Wp\Migrator;
use SpacePress\Wp\Plugin;

/** SpacePress-sync content from compiled sources, with one transaction per collection and no deletes. */
final class Seed {

	private const COUNTS = array( 'created', 'unchanged', 'skipped_existing', 'updated', 'trashed_skipped' );

	/**
	 * Install once per compiled seed, schema and runtime, after the app's kinds and storage are ready. Returns
	 * null once the seed is in, or the problem a previous request already found for this build.
	 *
	 * A record the seed refuses (a value the schema doesn't take, a body Markdown can't hold, a
	 * reference to nothing, an error one of the app's hooks throws) is refused the same way on
	 * every request, so the refusal is kept with the build that got it: the schema, the functions
	 * and the seed version, as a schema refusal is kept with its build. Requests after it report
	 * the problem without taking the lock or running the records again, until a build changes one
	 * of those or the plugin is activated again. Nothing else is kept: seed files that are missing
	 * or changed on disk (a plugin being copied in has them for a moment), a busy lock, a record
	 * edited mid-seed and a database error may all pass on the next request.
	 *
	 * $wait is how long to wait for a request that holds the seed lock, in seconds.
	 */
	public static function install( Plugin $plugin, string $versionFile, int $wait = 30 ): ?string { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$version = require $versionFile; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( ! is_array( $version ) ) {
			throw new \RuntimeException( 'Invalid seed version' );
		}
		$key    = self::option( $plugin );
		$marker = array(
			'version' => $version,
			'schema'  => $plugin->buildHash(),
			'runtime' => self::runtime(),
			'scope'   => self::scope( $plugin ),
		);
		if ( get_option( $key ) === $marker ) {
			return null;
		}
		$state   = hash(
			'sha256',
			implode(
				"\0",
				array(
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A build without compiled functions contributes an empty digest.
					(string) @hash_file( 'sha256', $plugin->dir . '/sp/app/functions.php' ),
					(string) Js::jsonStringify( $marker ),
				)
			)
		);
		$refused = get_option( $key . '_refused' );
		if ( is_array( $refused ) && ( $refused['state'] ?? null ) === $state ) {
			return (string) $refused['problem'];
		}
		try {
			Migrator::locked(
				$plugin->connection(),
				'seed',
				static function () use ( $plugin, $key, $version, $marker, $state ): void {
					// A request waiting for the first seed must see its committed marker.
					wp_cache_delete( $key, 'options' );
					wp_cache_delete( 'alloptions', 'options' );
					wp_cache_delete( 'notoptions', 'options' );
					if ( get_option( $key ) === $marker ) {
						return;
					}
					$seed = $plugin->dir . '/sp/app/seed';
					if ( is_dir( $seed ) ) {
						try {
							self::apply( $plugin, $seed, false, $version, true, $marker['runtime'] );
						} catch ( HttpError | JsError $error ) {
							if ( $error instanceof HttpError && ( $error->status >= 500 || 'sync_stale' === $error->errorCode ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
								throw $error;
							}
							$problem = 'Seed refused: ' . $error->getMessage() . '. Fix it and build again: the seed runs on the new build, or when the plugin is activated again.';
							update_option(
								$key . '_refused',
								array(
									'state'   => $state,
									'problem' => $problem,
								),
								false
							);

							throw new \RuntimeException( $problem, 0, $error );
						}
					} elseif ( array() !== $version ) {
						throw new \RuntimeException( 'Missing seed directory for a nonempty seed version' );
					}
					update_option( $key, $marker, false );
					delete_option( $key . '_refused' );
				},
				$wait
			);
		} catch ( LockBusy ) {
			// The lock's own message is about migrations; this one is held by a seed.
			throw new LockBusy( 'another request is still importing the seed content; try again shortly' );
		}

		return null;
	}

	/** Activating the plugin again compares every collection, including on the same build. */
	public static function retry( Plugin $plugin ): void {
		$key = self::option( $plugin );
		delete_option( $key . '_refused' );
		delete_option( $key . '_collections' );
		delete_option( $key );
	}

	private static function option( Plugin $plugin ): string {
		return 'sp_' . $plugin->schema->name() . '_seed';
	}

	public static function wpCli( Plugin $plugin, array $args, array $flags ): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		try {
			if ( $args !== array( 'seed' ) || array_diff( array_keys( $flags ), array( 'records', 'dry-run' ) ) !== array() // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
				|| ! is_string( $flags['records'] ?? null ) || '' === $flags['records']
				|| ( isset( $flags['dry-run'] ) && true !== $flags['dry-run'] ) ) {
				throw new HttpError( 400, 'invalid_command', 'Usage: seed --records=<dir> [--dry-run]' );
			}
			$receipt = isset( $flags['dry-run'] ) ? self::run( $plugin, $flags['records'], true ) : Migrator::locked(
				$plugin->connection(),
				'seed',
				static function () use ( $plugin, $flags ): array {
					// An earlier collection can commit even if a later one aborts the import.
					delete_option( self::option( $plugin ) . '_collections' );
					return self::apply( $plugin, $flags['records'], false, null, false, null );
				}
			);
			$out     = array( 'data' => $receipt );
			$skipped = array_sum( array_column( $receipt, 'skipped_existing' ) );
			if ( $skipped > 0 ) {
				$out['warnings'] = array(
					array(
						'code'   => 'sp_seed_skipped_existing',
						'count'  => $skipped,
						'detail' => 'Existing editable records kept their site content. Run spacepress sync to merge file edits.',
					),
				);
			}
			\WP_CLI::line( (string) Js::jsonStringify( $out ) );
			return 0;
		} catch ( \Throwable $e ) {
			\WP_CLI::line( (string) Js::jsonStringify( array( 'error' => App::problem( $e ) ) ) );
			return 1;
		}
	}

	/**
	 * Seed the records in $directory. With $remember (the compiled seed a build installs), a
	 * collection whose seed file, schema, referenced seed files and runtime all match what this
	 * database last seeded from is skipped. The counts reflect the saved result and report matching
	 * seed inputs as unchanged. Site edits and removals are kept. Other collections run record by
	 * record and are remembered after commit. A dry run neither skips nor remembers.
	 */
	public static function run( Plugin $plugin, string $directory, bool $dry = false, ?array $expectedHashes = null, bool $remember = false, ?string $runtime = null ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( $dry || ! $remember ) {
			return self::apply( $plugin, $directory, $dry, $expectedHashes, $remember, $runtime ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		}
		return Migrator::locked(
			$plugin->connection(),
			'seed',
			static fn (): array => self::apply( $plugin, $directory, false, $expectedHashes, true, $runtime ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		);
	}

	private static function apply( Plugin $plugin, string $directory, bool $dry, ?array $expectedHashes, bool $remember, ?string $runtime ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( ! is_dir( $directory ) ) {
			throw new HttpError( 400, 'invalid_command', 'Seed records directory does not exist.', '/records' );
		}
		if ( $remember && ! $dry && $plugin->connection()->inTransaction() ) {
			throw new \LogicException( 'Remembered seeds must commit each collection while holding the seed lock' );
		}
		$plugin->app();
		$entries = @scandir( $directory );
		if ( false === $entries ) {
			throw new \RuntimeException( 'Cannot list seed records' ); }
		$files = array();
		foreach ( $entries as $entry ) {
			// Hidden files and other extensions are not seed input.
			if ( '.' !== $entry[0] && ( str_ends_with( $entry, '.json' ) || str_ends_with( $entry, '.php' ) ) ) {
				$files[] = rtrim( $directory, '/' ) . '/' . $entry;
			}
		}
		sort( $files, SORT_STRING );
		$actual = array();
		if ( null !== $expectedHashes || ( $remember && ! $dry ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			foreach ( $files as $file ) {
				$actual[ basename( $file ) ] = hash_file( 'sha256', $file ); }
		}
		if ( null !== $expectedHashes ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			$mismatched = array();
			foreach ( array_keys( $expectedHashes + $actual ) as $name ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				if ( ! isset( $expectedHashes[ $name ], $actual[ $name ] ) || $actual[ $name ] !== $expectedHashes[ $name ] ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					$mismatched[] = $name;
				}
			}
			if ( array() !== $mismatched ) {
				sort( $mismatched, SORT_STRING );
				throw new \RuntimeException( 'Seed files do not match the compiled seed version: ' . implode( ', ', $mismatched ) );
			}
		}
		$files   = self::ordered( $plugin, $files );
		$digests = $remember && ! $dry ? self::digests( $plugin, $files, $actual, $runtime ) : array();
		$seeded  = array() === $digests ? array() : self::seeded( $plugin );
		$plan    = static function () use ( $plugin, $files, $dry, $digests, $seeded ): array {
			$receipt = array();
			foreach ( $files as $file ) {
				$name   = pathinfo( $file, PATHINFO_FILENAME );
				$digest = $digests[ $name ] ?? null;
				if ( null !== $digest && ( $seeded[ $name ]['digest'] ?? null ) === $digest && is_array( $seeded[ $name ]['counts'] ?? null ) ) {
					$receipt[ $name ] = self::replayed( $seeded[ $name ]['counts'] );
					continue;
				}
				try {
					$input = str_ends_with( $file, '.php' ) ? require $file : Seam::container( Js::decodeJson( (string) file_get_contents( $file ) ) );
				} catch ( \JsonException $e ) {
					throw new HttpError( 400, 'invalid_json', 'Invalid seed JSON: ' . $e->getMessage(), '/records/' . basename( $file ) );
				}
				$collection = $input['collection'] ?? null;
				if ( ! is_string( $collection ) || pathinfo( $file, PATHINFO_FILENAME ) !== $collection || isset( $receipt[ $collection ] ) ) {
					throw HttpError::invalidInput( 'Seed collection must match its filename.', '/collection' );
				}
				$spec = $plugin->schema->collection( $collection );
				if ( ( $spec['sync'] ?? null ) === null || ( $input['format'] ?? null ) !== $spec['sync']['format'] ) {
					throw HttpError::invalidInput( 'Seed format must match a synced collection.', '/format' );
				}
				$records = Seam::container( $input['records'] ?? null );
				if ( ! is_array( $records ) || ! array_is_list( $records ) ) {
					throw HttpError::invalidInput( 'Seed records must be a list.', '/records' );
				}
				// Only taxonomy hierarchies need parent-first records; ordinary references may cycle.
				if ( ( $spec['taxonomy'] ?? false ) && isset( $spec['columns']['parent']['references'] ) ) {
					$pending = $records;
					$records = array();
					$done    = array();
					while ( array() !== $pending ) {
						$progress = false;
						foreach ( $pending as $i => $record ) {
							$row    = Seam::container( $record );
							$fields = Seam::container( $row['fields'] ?? array() );
							$parent = $fields['parent'] ?? null;
							if ( null !== $parent && ! isset( $done[ $parent ] ) && array_filter( $pending, static fn ( $r ) => Seam::container( $r )['uid'] === $parent ) ) {
								continue; }
							$records[]           = $record;
							$done[ $row['uid'] ] = true;
							unset( $pending[ $i ] );
							$progress = true;
						}
						if ( ! $progress ) {
							throw HttpError::invalidInput( 'Cyclic parent terms', '/records' ); }
					}
				}
				$receipt[ $collection ] = $plugin->connection()->transaction(
					static function () use ( $collection, $spec, $records ): array {
						$counts = array_fill_keys( self::COUNTS, 0 );
						$seen   = array();
						foreach ( $records as $index => $record ) {
							$row = Seam::container( $record );
							$uid = $row['uid'] ?? null;
							if ( ! Uid::valid( $uid ) || isset( $seen[ $uid ] ) ) {
								throw HttpError::invalidInput( 'Seed records need unique valid uids.', '/records/' . $index . '/uid' );
							}
							$seen[ $uid ] = true;
							try {
								$counts[ Routes::seedRecord( $collection, $spec, $record ) ]++;
							} catch ( HttpError | JsError $e ) {
								// A compiled record carries the file it came from: the refusal names it.
								// (A subclass carries more than a message, and keeps its own.)
								$path = $row['path'] ?? null;
								if ( ! is_string( $path ) || '' === $path || ! in_array( $e::class, array( HttpError::class, JsError::class ), true ) ) {
									throw $e;
								}

								throw $e instanceof HttpError
								? new HttpError( $e->status, $e->errorCode, $path . ': ' . $e->getMessage(), $e->pointer ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
								: new JsError( $path . ': ' . $e->getMessage(), $e->jsName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
							}
						}
						return $counts;
					}
				);
				if ( null !== $digest ) {
					self::remember( $plugin, $collection, $digest, $receipt[ $collection ] );
				}
			}
			if ( $dry ) {
				throw new SeedDryRun( $receipt ); }
			return $receipt;
		};
		if ( ! $dry ) {
			return \SpacePress\Preview::seeding( $plan ); }
		try {
			return $plugin->connection()->transaction( $plan ); } catch ( SeedDryRun $rollback ) {
			return $rollback->counts; }
	}

	/**
	 * What a collection's seed depends on, per collection: this database, the runtime, the seed
	 * file's bytes, the collection's schema and the bytes of the seed files it references (their
	 * records are what its references resolve to). Null for a collection that can't be digested.
	 *
	 * @param array<string, string|false> $hashes each file's SHA-256, by basename
	 * @return array<string, ?string>
	 */
	private static function digests( Plugin $plugin, array $files, array $hashes, ?string $runtime ): array {
		$bytes = array();
		foreach ( $files as $file ) {
			// Two files for one collection (`notes.json`, `notes.php`) are refused when read, never replayed.
			$name           = pathinfo( $file, PATHINFO_FILENAME );
			$hash           = $hashes[ basename( $file ) ] ?? false;
			$bytes[ $name ] = false === $hash || array_key_exists( $name, $bytes ) ? null : basename( $file ) . ':' . $hash;
		}
		$runtime ??= self::runtime();

		$digests = array();
		foreach ( self::dependencies( $plugin, array_keys( $bytes ) ) as $name => $targets ) {
			$spec  = wp_json_encode( $plugin->schema->collection( $name ) );
			$parts = array( $runtime, $bytes[ $name ], false === $spec ? null : $spec );
			sort( $targets, SORT_STRING );
			foreach ( $targets as $target ) {
				$parts[] = $bytes[ $target ];
			}
			$digests[ $name ] = in_array( null, $parts, true ) ? null : hash( 'sha256', implode( "\0", $parts ) );
		}

		return $digests;
	}

	/** @return array<string, list<string>> each collection's referenced collections among $names */
	private static function dependencies( Plugin $plugin, array $names ): array {
		$names        = array_fill_keys( $names, true );
		$dependencies = array();
		foreach ( $names as $name => $_ ) {
			$dependencies[ $name ] = array();
			foreach ( $plugin->schema->collection( $name )['columns'] as $column ) {
				$target = $column['references']['collection'] ?? null;
				if ( null !== $target && isset( $names[ $target ] ) ) {
					$dependencies[ $name ][] = $target; }
			}
		}

		return $dependencies;
	}

	/**
	 * The collections this database last seeded, by name: `{digest, counts}`. The option is kept with
	 * the database and table prefix it was written for, so one copied into another database (a
	 * preview cloned from production) is not taken for that database's own.
	 */
	private static function seeded( Plugin $plugin ): array {
		$kept = get_option( self::option( $plugin ) . '_collections' );

		return is_array( $kept ) && ( $kept['scope'] ?? null ) === self::scope( $plugin ) && is_array( $kept['collections'] ?? null ) ? $kept['collections'] : array();
	}

	private static function remember( Plugin $plugin, string $collection, string $digest, array $counts ): void {
		$collections                = self::seeded( $plugin );
		$collections[ $collection ] = array(
			'digest' => $digest,
			'counts' => $counts,
		);
		update_option(
			self::option( $plugin ) . '_collections',
			array(
				'scope'       => self::scope( $plugin ),
				'collections' => $collections,
			),
			false
		);
	}

	/**
	 * Replay the last run's counts for matching seed inputs. Report its creates and updates as
	 * unchanged and carry over its counts for edited or trashed records that were kept.
	 */
	private static function replayed( array $last ): array {
		$counts                     = array_fill_keys( self::COUNTS, 0 );
		$counts['unchanged']        = (int) ( $last['created'] ?? 0 ) + (int) ( $last['updated'] ?? 0 ) + (int) ( $last['unchanged'] ?? 0 );
		$counts['skipped_existing'] = (int) ( $last['skipped_existing'] ?? 0 );
		$counts['trashed_skipped']  = (int) ( $last['trashed_skipped'] ?? 0 );

		return $counts;
	}

	private static function scope( Plugin $plugin ): string {
		$db       = $plugin->connection();
		$location = $db->sqlite() ? ( defined( 'DB_PATH' ) ? DB_PATH : DB_DIR . '/' . DB_FILE ) : DB_HOST;
		return hash( 'sha256', implode( "\0", array( $db->sqlite() ? 'sqlite' : 'mysql', $location, DB_NAME, $db->prefix() ) ) );
	}

	private static function runtime(): string {
		return defined( 'SP_RUNTIME_HASH' ) ? (string) SP_RUNTIME_HASH : \SpacePress\Wp\Runtime::VERSION;
	}

	/** Dependencies first; schema cycles stay together, in deterministic source order. */
	private static function ordered( Plugin $plugin, array $files ): array {
		$names        = array_fill_keys( array_map( static fn ( $file ) => pathinfo( $file, PATHINFO_FILENAME ), $files ), true );
		$dependencies = self::dependencies( $plugin, array_keys( $names ) );
		// Tarjan's traversal emits each strongly connected component after its dependencies.
		// Cyclic schemas can have null/omitted or already-stored references; Wire checks actual UIDs.
		$indices = array();
		$low     = array();
		$stack   = array();
		$active  = array();
		$ordered = array();
		$visit   = static function ( string $name ) use ( &$visit, &$indices, &$low, &$stack, &$active, &$ordered, $dependencies, $files ): void {
			$indices[ $name ] = $low[ $name ] = count( $indices ); // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found -- Keep the assignment and its test together.
			$stack[]          = $name;
			$active[ $name ]  = true;
			foreach ( $dependencies[ $name ] as $target ) {
				if ( ! isset( $indices[ $target ] ) ) {
					$visit( $target );
					$low[ $name ] = min( $low[ $name ], $low[ $target ] );
				} elseif ( isset( $active[ $target ] ) ) {
					$low[ $name ] = min( $low[ $name ], $indices[ $target ] ); }
			}
			if ( $low[ $name ] !== $indices[ $name ] ) {
				return; }
			$component = array();
			do {
				$member = array_pop( $stack );
				unset( $active[ $member ] );
				$component[ $member ] = true;
			} while ( $member !== $name );
			foreach ( $files as $file ) {
				if ( isset( $component[ pathinfo( $file, PATHINFO_FILENAME ) ] ) ) {
					$ordered[] = $file; }
			}
		};
		foreach ( $names as $name => $_ ) {
			if ( ! isset( $indices[ $name ] ) ) {
				$visit( $name ); }
		}
		return $ordered;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep the existing autoload and declaration layout.
final class SeedDryRun extends \RuntimeException {

	public function __construct( public readonly array $counts ) {
		parent::__construct( 'rollback seed dry run' ); }
}
