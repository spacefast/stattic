<?php

declare(strict_types=1);

namespace SpacePress\Live;

use SpacePress\Extensions;
use SpacePress\SystemTables;
use SpacePress\Wp\CompositeStore;
use SpacePress\Wp\Connection;

use function SpacePress\db;

/**
 * Change counters for reactive queries (docs/decisions/2026-11-13-reactive-queries.md), in one
 * table, `sp__versions`. Each kind has up to two:
 *
 * - `all` counts every committed transaction that wrote a row of the kind;
 * - `published` (kinds with drafts) counts only those that wrote a row which is published before
 *   or after the write, so a visitor who reads published rows only never has a counter that moves
 *   for a draft.
 *
 * Every pipeline write reports through Extensions::onWritten inside its transaction: API and
 * action writes, hooks, jobs, the CLI, wp-admin and core REST saves. The counters are written as
 * that transaction's last statements, just before COMMIT. They commit or roll back with the
 * write, and a kind's counter row is locked only while the commit runs, so a slow handler never
 * makes other writers of the kind wait. Kinds are taken in name order, so transactions that wrote
 * the same kinds can't deadlock on their counters.
 *
 * The numbers never leave the server in the clear: Token seals them.
 */
final class Versions {

	public const ALL         = 'all';
	public const PUBLISHED   = 'published';
	public const CACHE_GROUP = 'sp_live_revisions';
	public const CACHE_TTL   = 3600;

	/** @var array<string, bool> collection => whether its `published` counter moves too */
	private static array $pending = array();
	private static bool $armed    = false;

	/** @var array<string, int> "kind\0scope" => committed revision bumped during this HTTP request */
	private static array $request_bumps = array();

	public static function register(): void {
		$text = 'COLLATE utf8mb4_bin';
		SystemTables::register(
			'__sp_versions',
			array(
				"CREATE TABLE IF NOT EXISTS `{prefix}sp__versions` (`kind` VARCHAR(191) $text NOT NULL, `scope` VARCHAR(16) $text NOT NULL, `version` BIGINT UNSIGNED NOT NULL, PRIMARY KEY (`kind`, `scope`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin",
			)
		);
		Extensions::onWritten( self::written( ... ) );
		if ( function_exists( 'add_action' ) ) {
			// Moving a post to the trash or out of it is a status change WordPress makes without
			// SpacePress's write path (the editor's save hooks skip trashed posts): count it here.
			add_action( 'transition_post_status', array( self::class, 'trashed' ), 10, 3 );
		}
	}

	/** `transition_post_status`: a post of a SpacePress kind moved into or out of the trash. */
	public static function trashed( string $new, string $old, \WP_Post $post ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- Preserve the existing PHP parameter name.
		if ( $new === $old || ( 'trash' !== $new && 'trash' !== $old ) ) {
			return;
		}
		$collection = \SpacePress\Wp\CoreAccess::collection( $post->post_type );
		$store      = null === $collection ? null : db()->store();
		if ( null === $collection || ! $store instanceof CompositeStore ) {
			return;
		}
		self::touch( $store->db, $collection, 'publish' === $new || 'publish' === $old );
	}

	/** Extensions::onWritten: inside the write's transaction. */
	public static function written( string $op, string $collection, array $row, ?array $previous ): void {
		$db    = db();
		$spec  = $db->schema()->collections()[ $collection ] ?? null;
		$store = $db->store();
		if ( null === $spec || ! $store instanceof CompositeStore ) {
			return;
		}
		// Published before or after. A row whose status can't be told counts as published: a
		// counter may move once too often, never once too rarely. A kind without drafts has no
		// `published` counter.
		$draft = static fn ( ?array $r ): bool => null === $r || ( array_key_exists( 'status', $r ) && 'published' !== $r['status'] );
		self::touch( $store->db, $collection, ( $spec['drafts'] ?? false ) && ( ! $draft( $row ) || ! $draft( $previous ) ) );
	}

	/**
	 * Counts one change to $collection in $connection's open transaction, or at once when none is
	 * open; $published also moves the `published` counter of a kind with drafts. For writes that
	 * don't pass the write pipeline (scheduled promotion).
	 */
	public static function touch( Connection $connection, string $collection, bool $published = false ): void {
		self::$pending[ $collection ] = ( $published || ( self::$pending[ $collection ] ?? false ) );
		if ( self::$armed ) {
			return;
		}
		self::$armed = true;
		if ( ! $connection->inTransaction() ) {
			$committed = array();
			$connection->transaction(
				static function () use ( $connection, &$committed ): void {
					$committed = self::flush( $connection );
				}
			);
			self::publish_committed( $committed );

			return;
		}
		$committed = array();
		$connection->onRollback(
			static function () use ( &$committed ): void {
				self::$pending = array();
				self::$armed   = false;
				$committed     = array();
			}
		);
		$connection->beforeCommit(
			static function () use ( $connection, &$committed ): void {
				$committed = self::flush( $connection );
			}
		);
		$connection->afterCommit(
			static function () use ( &$committed ): void {
				if ( array() !== $committed ) {
					self::publish_committed( $committed );
				}
			}
		);
	}

	/**
	 * The committing transaction's last statements: bump each touched counter and read back its
	 * exact committed version while still holding the row lock.
	 *
	 * @return list<array{string, string, int}> committed [kind, scope, version] tuples
	 */
	private static function flush( Connection $connection ): array {
		$pending       = self::$pending;
		self::$pending = array();
		self::$armed   = false;
		ksort( $pending, SORT_STRING );
		$table = self::table( $connection );
		$pairs = array();
		foreach ( $pending as $kind => $published ) {
			foreach ( $published ? array( self::ALL, self::PUBLISHED ) : array( self::ALL ) as $scope ) {
				$connection->run( "INSERT INTO $table (`kind`, `scope`, `version`) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE `version` = `version` + 1", array( (string) $kind, $scope ) );
				$pairs[] = array( (string) $kind, $scope );
			}
		}
		$versions  = self::read( $connection, $pairs );
		$committed = array();
		foreach ( $pairs as $i => [$kind, $scope] ) {
			$committed[] = array( $kind, $scope, $versions[ $i ] ?? 1 );
		}

		return $committed;
	}

	/**
	 * Record committed DB revisions for response piggybacking and invalidate cached revision
	 * entries by atomically advancing each counter's cache generation. Failures in the cache layer
	 * are logged and never alter the outcome of an already-committed write.
	 *
	 * @param list<array{string, string, int}> $committed [kind, scope, version]
	 */
	private static function publish_committed( array $committed ): void {
		if ( array() === $committed ) {
			return;
		}
		foreach ( $committed as [$kind, $scope, $version] ) {
			$key                         = "$kind\0$scope";
			self::$request_bumps[ $key ] = max( (int) ( self::$request_bumps[ $key ] ?? 0 ), $version );
		}
		if ( ! function_exists( 'wp_cache_incr' ) ) {
			return;
		}
		try {
			foreach ( $committed as [$kind, $scope, $version] ) {
				$gen_key = self::gen_key( $kind, $scope );
				$next    = wp_cache_incr( $gen_key, 1, self::CACHE_GROUP );
				if ( ! is_int( $next ) || $next <= 0 ) {
					$seed  = random_int( 1, 1_000_000_000 );
					$added = function_exists( 'wp_cache_add' ) && wp_cache_add( $gen_key, $seed, self::CACHE_GROUP );
					if ( ! $added ) {
						$bumped = wp_cache_incr( $gen_key, 1, self::CACHE_GROUP );
						if ( ( ! is_int( $bumped ) || $bumped <= 0 ) && function_exists( 'wp_cache_delete' ) ) {
							wp_cache_delete( $gen_key, self::CACHE_GROUP );
						}
					}
				}
			}
		} catch ( \Throwable $e ) {
			error_log( '[spacepress] live revision cache publication failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Read topic revisions fast from the WordPress object cache, falling back to the
	 * `sp__versions` database table on misses and warming an immutable generation-keyed entry via
	 * `wp_cache_add`.
	 *
	 * Because commits advance the generation key atomically with `wp_cache_incr` and readers only
	 * write immutable `rev:<kind>:<scope>:<gen>` entries with `wp_cache_add`, concurrent cold
	 * fills can never lower a shared revision or diverge from the committed database counter.
	 *
	 * When `$bypass_local_cache` is true on hosts without a persistent external object cache, reads
	 * go straight to the DB so long-lived streams (SSE) observe writes from other PHP workers. On
	 * hosts with an external object cache, `$force = true` bypasses the drop-in's per-request PHP
	 * array cache so SSE reads fresh values from Redis/Memcached.
	 *
	 * @param list<array{string, string}> $pairs [kind, scope]
	 * @return list<int>
	 */
	public static function read_fast( Connection $connection, array $pairs, bool $bypass_local_cache = false ): array {
		if ( array() === $pairs ) {
			return array();
		}
		$ext_cache = function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
		$use_cache = function_exists( 'wp_cache_get' ) && function_exists( 'wp_cache_add' ) && ( $ext_cache || ! $bypass_local_cache );
		if ( ! $use_cache ) {
			return self::read( $connection, $pairs );
		}
		$out     = array();
		$missing = array();
		$gens    = array();
		foreach ( $pairs as $i => [$kind, $scope] ) {
			$gen_key = self::gen_key( $kind, $scope );
			$g_found = false;
			$gen     = wp_cache_get( $gen_key, self::CACHE_GROUP, $bypass_local_cache, $g_found );
			if ( ! $g_found || ! is_numeric( $gen ) || (int) $gen <= 0 ) {
				$seed = random_int( 1, 1_000_000_000 );
				if ( wp_cache_add( $gen_key, $seed, self::CACHE_GROUP ) ) {
					$gen = $seed;
				} else {
					$gen = wp_cache_get( $gen_key, self::CACHE_GROUP, true, $g_found );
				}
			}
			$gen_int = is_numeric( $gen ) && (int) $gen > 0 ? (int) $gen : 0;
			if ( $gen_int > 0 ) {
				$v_found = false;
				$val     = wp_cache_get( self::cache_key( $kind, $scope, $gen_int ), self::CACHE_GROUP, $bypass_local_cache, $v_found );
				if ( $v_found && is_numeric( $val ) ) {
					$out[ $i ] = (int) $val;
					continue;
				}
				$gens[ $i ] = $gen_int;
			}
			$missing[ $i ] = array( $kind, $scope );
		}
		if ( array() !== $missing ) {
			$from_db = self::read( $connection, array_values( $missing ) );
			$idx     = 0;
			foreach ( $missing as $i => [$kind, $scope] ) {
				$version   = $from_db[ $idx++ ] ?? 0;
				$out[ $i ] = $version;
				if ( isset( $gens[ $i ] ) ) {
					wp_cache_add( self::cache_key( $kind, $scope, $gens[ $i ] ), $version, self::CACHE_GROUP, self::CACHE_TTL );
				}
			}
		}
		ksort( $out );

		return array_values( $out );
	}

	/**
	 * Read the currently cached revision for `($kind, $scope)` without hitting the database, or
	 * `null` on a cache miss.
	 */
	public static function cached_version( string $kind, string $scope, bool $force = false ): ?int {
		if ( ! function_exists( 'wp_cache_get' ) ) {
			return null;
		}
		$g_found = false;
		$gen     = wp_cache_get( self::gen_key( $kind, $scope ), self::CACHE_GROUP, $force, $g_found );
		if ( ! $g_found || ! is_numeric( $gen ) || (int) $gen <= 0 ) {
			return null;
		}
		$v_found = false;
		$val     = wp_cache_get( self::cache_key( $kind, $scope, (int) $gen ), self::CACHE_GROUP, $force, $v_found );

		return $v_found && is_numeric( $val ) ? (int) $val : null;
	}

	/**
	 * Committed topic bumps observed during this PHP request (`"kind\0scope" => version`).
	 *
	 * @return array<string, int>
	 */
	public static function request_bumps(): array {
		return self::$request_bumps;
	}

	/**
	 * Merge previously captured per-request bumps back into the current ledger (for nested dispatches).
	 *
	 * @param array<string, int> $bumps
	 */
	public static function merge_request_bumps( array $bumps ): void {
		foreach ( $bumps as $key => $version ) {
			self::$request_bumps[ $key ] = max( (int) ( self::$request_bumps[ $key ] ?? 0 ), (int) $version );
		}
	}

	/** Reset the per-request committed bump ledger (used between isolated requests and tests). */
	public static function reset_request_bumps(): void {
		self::$request_bumps = array();
	}

	/** Object-cache generation key for one `(kind, scope)` invalidation epoch. */
	public static function gen_key( string $kind, string $scope ): string {
		return 'gen:' . $kind . ':' . $scope;
	}

	/** Object-cache key for one `(kind, scope)` cached revision value. */
	public static function cache_key( string $kind, string $scope, ?int $gen = null ): string {
		return null === $gen ? 'rev:' . $kind . ':' . $scope : 'rev:' . $kind . ':' . $scope . ':' . $gen;
	}

	/**
	 * The counters of $pairs as they stand now, 0 for one never written, in $pairs' order.
	 *
	 * @param list<array{string, string}> $pairs [kind, scope]
	 * @return list<int>
	 */
	public static function read( Connection $connection, array $pairs ): array {
		if ( array() === $pairs ) {
			return array();
		}
		$where  = array();
		$params = array();
		foreach ( $pairs as [$kind, $scope] ) {
			$where[]  = '(`kind` = ? AND `scope` = ?)';
			$params[] = $kind;
			$params[] = $scope;
		}
		$found = array();
		foreach ( $connection->run( 'SELECT `kind`, `scope`, `version` FROM ' . self::table( $connection ) . ' WHERE ' . implode( ' OR ', $where ), $params ) as $row ) {
			$found[ $row['kind'] . "\0" . $row['scope'] ] = (int) $row['version'];
		}

		return array_map( static fn ( array $pair ): int => $found[ $pair[0] . "\0" . $pair[1] ] ?? 0, $pairs );
	}

	private static function table( Connection $connection ): string {
		return '`' . $connection->prefix() . 'sp__versions`';
	}
}
