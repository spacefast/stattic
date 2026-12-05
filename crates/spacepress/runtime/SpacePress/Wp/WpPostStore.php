<?php

declare(strict_types=1);

namespace SpacePress\Wp;

use SpacePress\ColumnRef;
use SpacePress\Dialect;
use SpacePress\HttpError;
use SpacePress\Js;
use SpacePress\Schema;
use SpacePress\Source;
use SpacePress\Store;

/**
 * Post-backed collections (§4.2, §3.5.1): the row is the `wp_posts` row plus its SCF postmeta.
 * Reads run the compiled SQL over wp_posts/wp_postmeta directly (one LEFT JOIN per used meta
 * column); serialized lists are normalised to JSON and group/repeater/blocks are filled from SCF
 * after the query. Writes go through wp_insert_post/wp_update_post + update_field inside the
 * request transaction, with editor hooks muted (Connection::core).
 */
final class WpPostStore implements Store {

	/** The sync uid (§5.3): hidden meta, not an SCF field. */
	public const UID_META           = '_sp_uid';
	public const CREATED_AT_META    = '_sp_created_at';
	public const UPDATED_AT_META    = '_sp_updated_at';
	public const DELETED_AT_META    = '_sp_deleted_at';
	public const DELETED_BY_META    = '_sp_deleted_by';
	public const DELETED_GROUP_META = '_sp_deleted_group';

	/** @var array<string, Source> */
	private array $sources = array();
	/** Trashed posts are read too ({@see withTrash()}). */
	private bool $trashVisible = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** While set, password visibility is decided in SQL only ({@see withSqlVisibility()}). */
	private bool $sqlVisibility = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** @var array<string, array{sql: string, params: list<mixed>}> the posts a SQL-only check is about */
	private array $sqlScope = array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** @var array<string, array> Request-local SQL visibility guards. */
	private array $visibility         = array();
	private int $visibilityGeneration = -1; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.

	/** Maximum distinct post passwords hashed against a `wp-postpass_*` cookie per request. */
	public const MAX_PASSWORD_HASH_CHECKS = 16;
	/** Count of phpass CheckPassword() calls executed (for tests and telemetry). */
	public static int $passwordHashChecks = 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.

	/** @var ?array{collection: string, viewer: \SpacePress\Viewer, password: string} */
	private ?array $readPassword = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** Optional single post ID narrowing cookie verification on item reads. */
	private ?int $passwordPostId   = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	private ?\PasswordHash $hasher = null;
	/** @var array<string, string> cookie phpass hash => matched uppercase hex password */
	private array $cookieMatch = array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** @var array<string, array<string, bool>> cookie phpass hash => [uppercase hex password => matched] */
	private array $cookieChecked = array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.

	/** What follows the item's id in the name of its staged revision ({@see stagedName()}). */
	public const STAGED_SUFFIX = '-autosave-staged-v1';

	/**
	 * Above this many custom meta fields, non-shadow (pending-backfill or revision) reads avoid
	 * per-field `wp_postmeta` projection joins (staying safely under MySQL's 61-table join ceiling)
	 * and hydrate projected meta fields via one batched `update_meta_cache()` pass.
	 */
	private const WIDE_META_THRESHOLD = 40;

	private readonly PostMetaShadow $shadow;

	public function __construct(
		private readonly Connection $db,
		private readonly Schema $schema,
		private readonly Dialect $dialect,
	) {
		// Core moves the posts stamp before a transaction commits. Move it again on commit
		// so a reader still seeing the old data cannot leave its hint under the current stamp.
		$this->db->watchPostWrites();
		$this->shadow = new PostMetaShadow( $this->db, $this->schema );
	}

	public function shadow(): PostMetaShadow {
		return $this->shadow;
	}

	public function afterCommit( callable $fn ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		$this->db->afterCommit( $fn );
	}

	public function applySystemStatements( array $statements ): void {
		$this->db->applySystemStatements( $statements );
	}

	public function transaction( callable $fn ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		return $this->db->transaction( $fn );
	}

	public function dialect(): Dialect {
		return $this->dialect;
	}

	// ================================================================ reads

	public function source( string $collection ): Source {
		$use_shadow = $this->shadow->is_ready( $collection );
		$key        = $this->db->prefix() . ':' . $collection . ( $this->trashVisible ? ':trash' : '' ) . ( $use_shadow ? ':shadow' : ':meta' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$source     = $this->sources[ $key ] ??= $this->build_source( $collection, $this->trashVisible, $use_shadow ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		if ( ! $this->trashVisible ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			return $source;
		}

		return new Source( $source->table, str_replace( "NOT IN ('trash', ", 'NOT IN (', $source->baseWhere ), $source->columns ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
	}

	/**
	 * Run $fn with trashed posts readable: what wp-admin's own trash, untrash and permanent delete
	 * need to know of the row (its status reads as `draft`). Every other read leaves the trash out.
	 */
	public function withTrash( callable $fn ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		$previous           = $this->trashVisible; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->trashVisible = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		try {
			return $fn();
		} finally {
			$this->trashVisible = $previous; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
	}

	public function showsUnique( string $collection, string $column, \SpacePress\Viewer $viewer ): bool {
		return false;
	}

	/**
	 * Run $fn with password visibility decided in SQL only ({@see passwordGuard()}), loading no post:
	 * for a delete's check about the posts that reference a row. It fails closed: a protected post the
	 * viewer's password proof doesn't open counts as hidden, even for an editor. Nothing is cached.
	 * $scope is a query for the ids of the posts in question, per collection: a post-password cookie
	 * is checked only against the passwords those posts hold. A collection outside it opens no
	 * protected post by cookie.
	 *
	 * @param array<string, array{sql: string, params: list<mixed>}> $scope
	 */
	public function withSqlVisibility( callable $fn, array $scope = array() ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		$previous            = array( $this->sqlVisibility, $this->sqlScope ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->sqlVisibility = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->sqlScope      = $scope; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		try {
			return $fn();
		} finally {
			[$this->sqlVisibility, $this->sqlScope] = $previous; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
	}

	/** Narrow `wp-postpass_*` cookie verification to a single post ID when reading one item. */
	public function withPasswordPostId( ?int $postId, callable $fn ): mixed { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP method name. Preserve the existing PHP variable name. Preserve the existing PHP parameter name.
		$previous             = $this->passwordPostId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->passwordPostId = null !== $postId && $postId > 0 ? $postId : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP property name. Preserve the existing PHP variable name.
		try {
			return $fn();
		} finally {
			$this->passwordPostId = $previous; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
	}

	public function readGuards( string $collection, \SpacePress\Viewer $viewer, bool $forSelect = false ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( $this->sqlVisibility ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			$spec   = $this->schema->collection( $collection );
			$native = ( $spec['native'] ?? false ) ? NativePosts::readGuard( $this->db, $viewer ) : null;
			$guard  = $this->password_guard( $collection, $viewer, $spec, $this->sqlScope[ $collection ] ?? false ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.

			return null === $native ? array( $guard ) : array( $native, $guard );
		}
		if ( $this->visibilityGeneration !== CoreAccess::generation() ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing PHP property name. Preserve the existing comparison order.
			$this->visibility           = array();
			$this->visibilityGeneration = CoreAccess::generation(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
		$key = serialize( array( $collection, $viewer->user, $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] ?? null, $this->readPassword, $forSelect, $this->trashVisible, $this->passwordPostId ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP property name. Preserve the existing PHP variable name.
		if ( array_key_exists( $key, $this->visibility ) ) {
			return $this->visibility[ $key ];
		}
		$spec = $this->schema->collection( $collection );
		// WordPress's own posts: an unpublished post is read only by whom core lets read it (its author,
		// editors), whatever the app's rule says; the rule can only narrow that.
		if ( $spec['native'] ?? false ) {
			$native = NativePosts::readGuard( $this->db, $viewer );
			if ( null !== $native ) {
				return $this->visibility[ $key ] = array( $native, ...$this->password_guards( $collection, $viewer, $spec, $forSelect ) ); // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Keep the assignment and its test together. Preserve the existing PHP variable name.
			}
		}
		return $this->visibility[ $key ] = $this->password_guards( $collection, $viewer, $spec, $forSelect ); // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Keep the assignment and its test together. Preserve the existing PHP variable name.
	}

	/** @return list<array|\SpacePress\SqlPredicate> the password-protection guards of a post kind for $viewer */
	private function password_guards( string $collection, \SpacePress\Viewer $viewer, array $spec, bool $forSelect ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$statusFilter = $this->trashVisible // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP variable name. Preserve the existing PHP property name.
			? "post_status NOT IN ('auto-draft', 'inherit')"
			: "post_status NOT IN ('trash', 'auto-draft', 'inherit')";
		$type         = (string) $spec['wp']['postType'];
		if ( null === $viewer->user ) {
			$guard = $this->password_guard( $collection, $viewer, $spec );
			if ( $forSelect ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				return array( $guard );
			}
			// An empty scope certifies that even consumers which run their own query can see every row.
			$hidden = $this->db->run(
				'SELECT 1 FROM `' . $this->db->wpdb()->posts . '` p WHERE p.post_type = ? AND p.' . $statusFilter . ' AND NOT (' // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				. str_replace( '{a}', 'p', $guard->sql ) . ') LIMIT 1',
				array( $type, ...$guard->params ),
			);
			return array() === $hidden ? array() : array( $guard );
		}

		$public = self::password_predicate( array( '', '30' ) );
		$stamp  = null;
		$key    = "spacepress-unprotected:$type";
		if ( $forSelect && ! $this->db->inTransaction() ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			$cached = wp_cache_get_multiple( array( 'last_changed', $key ), 'posts' );
			$stamp  = ( $cached['last_changed'] ?? false ) ?: wp_cache_get_last_changed( 'posts' ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep the existing falsey fallback.
			if ( ( $cached[ $key ] ?? false ) === $stamp ) {
				// A concurrent write can invalidate this hint after it is read. The row query still
				// tests the actual password. A cached absence cannot make a protected row readable.
				return array( $public );
			}
		}
		$hidden            = array();
		$editable          = array();
		$acceptedPasswords = array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$posts             = $this->db->run(
			'SELECT ID, post_password FROM `' . $this->db->wpdb()->posts . '` WHERE post_type = ? AND ' . $statusFilter . ' AND HEX(post_password) NOT IN (?, ?)', // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			array( $type, ...$public->params ),
		);
		if ( array() === $posts && null !== $stamp ) {
			wp_cache_set( $key, $stamp, 'posts', 5 * MINUTE_IN_SECONDS );
		}
		_prime_post_caches( array_map( 'intval', array_column( $posts, 'ID' ) ), false, false );
		if ( null !== $this->passwordPostId && array() !== $posts ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			// Prioritize the targeted item's password before unrelated posts can spend the hash budget.
			foreach ( $posts as $idx => $candidate ) {
				if ( (int) $candidate['ID'] === $this->passwordPostId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
					if ( 0 !== $idx ) {
						unset( $posts[ $idx ] );
						array_unshift( $posts, $candidate );
					}
					break;
				}
			}
		}
		foreach ( $posts as $row ) {
			$id   = (int) $row['ID'];
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				throw new HttpError( 503, 'storage_unavailable', 'Post storage is unavailable. Please retry.' );
			}
			$password = (string) $row['post_password'];
			$hex      = strtoupper( bin2hex( $password ) );
			if ( $acceptedPasswords[ $hex ] ??= $this->password_accepted( $password, $collection, $viewer ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, Generic.CodeAnalysis.AssignmentInCondition.Found -- Preserve the existing PHP variable name. Keep the assignment and its test together.
				continue;
			}
			if ( user_can( $viewer->user['id'], 'edit_post', $id ) ) {
				$editable[] = $id;
			} else {
				$hidden[] = $id;
			}
		}
		if ( ! $forSelect ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			return array() === $hidden ? array() : array( array( $spec['primaryKey'] => array( 'notIn' => $hidden ) ) );
		}
		// A password proof still has to match the row when SQL reads it. Editors may read the
		// rows they can edit independently of which password those rows hold.
		$passwords = self::password_predicate( array( ...$public->params, ...array_map( 'strval', array_keys( array_filter( $acceptedPasswords ) ) ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( array() === $editable ) {
			return array( $passwords );
		}
		$placeholders = implode( ', ', array_fill( 0, count( $editable ), '?' ) );

		return array( new \SpacePress\SqlPredicate( "({$passwords->sql} OR {a}.ID IN ($placeholders))", array( ...$passwords->params, ...$editable ) ) );
	}

	/**
	 * @param array{sql: string, params: list<mixed>}|false|null $scope the ids of the posts a cookie is
	 *   checked against: null for every post of the kind, false for none
	 */
	private function password_guard( string $collection, \SpacePress\Viewer $viewer, array $spec, array|false|null $scope = null ): \SpacePress\SqlPredicate {
		// HEX preserves byte equality, including case and trailing spaces, on both MySQL
		// and the SQLite translator. The site's text collation must not unlock a password.
		$accepted = array( '', '30' ); // WordPress treats exactly '' and '0' as public.
		$proof    = $this->readPassword; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		if ( null !== $proof && $proof['collection'] === $collection && $proof['viewer']->user === $viewer->user ) {
			$accepted[] = strtoupper( bin2hex( $proof['password'] ) );
		}
		$hash = false === $scope ? null : self::postpass_cookie();
		if ( null !== $hash ) {
			if ( isset( $this->cookieMatch[ $hash ] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
				$accepted[] = $this->cookieMatch[ $hash ]; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			} elseif ( count( $this->cookieChecked[ $hash ] ?? array() ) < self::MAX_PASSWORD_HASH_CHECKS ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
				if ( null === $scope && null !== $this->passwordPostId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
					$passwords = $this->db->run(
						'SELECT HEX(post_password) AS password FROM `' . $this->db->wpdb()->posts . '` WHERE ID = ? AND post_type = ? AND HEX(post_password) NOT IN (?, ?) LIMIT 1',
						array( $this->passwordPostId, $spec['wp']['postType'], '', '30' ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
					);
				} else {
					$limit     = self::MAX_PASSWORD_HASH_CHECKS;
					$passwords = $this->db->run(
						'SELECT DISTINCT HEX(post_password) AS password FROM `' . $this->db->wpdb()->posts . '` WHERE post_type = ? AND HEX(post_password) NOT IN (?, ?)'
						. ( null === $scope ? ' LIMIT ' . $limit : ' AND ID IN (' . $scope['sql'] . ') LIMIT ' . $limit . $this->dialect->writeLock() ),
						array( $spec['wp']['postType'], '', '30', ...( $scope['params'] ?? array() ) ),
					);
				}
				foreach ( $passwords as $row ) {
					$hex = strtoupper( (string) $row['password'] );
					if ( $this->check_cookie_hex( $hex, $hash ) ) {
						$accepted[] = $hex;
						break; // One cookie hash matches at most one distinct plaintext password.
					}
				}
			}
		}
		return self::password_predicate( array_values( array_unique( $accepted ) ) );
	}

	/**
	 * Verify a `wp-postpass_*` cookie against one known post ID first so an item route or single-post
	 * capability check never exhausts the collection-wide hash budget on unrelated posts first.
	 */
	public function primeCookieForPost( string $collection, int $post_id ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( $post_id <= 0 ) {
			return;
		}
		$hash = self::postpass_cookie();
		if ( null === $hash || isset( $this->cookieMatch[ $hash ] ) || count( $this->cookieChecked[ $hash ] ?? array() ) >= self::MAX_PASSWORD_HASH_CHECKS ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			return;
		}
		$spec = $this->schema->collection( $collection );
		$rows = $this->db->run(
			'SELECT HEX(post_password) AS password FROM `' . $this->db->wpdb()->posts . '` WHERE ID = ? AND post_type = ? AND HEX(post_password) NOT IN (?, ?) LIMIT 1',
			array( $post_id, $spec['wp']['postType'], '', '30' ),
		);
		if ( isset( $rows[0]['password'] ) ) {
			$this->check_cookie_hex( strtoupper( (string) $rows[0]['password'] ), $hash );
		}
	}

	/** True when a structurally valid WordPress `wp-postpass_*` cookie is present on this request. */
	public static function hasPostPassCookie(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		return null !== self::postpass_cookie();
	}

	/**
	 * Validate the WordPress `wp-postpass_*` cookie shape and phpass cost before touching the DB or
	 * phpass. WordPress's `PasswordHash(8, true)` emits cost digit `B` (2^13 iterations); allowing
	 * `[5-9A-D]` (cost 7..15, at most 2^15 MD5 iterations) covers WordPress hashes while rejecting
	 * crafted high-cost cookies such as `$P$S...` (2^30 iterations).
	 */
	private static function postpass_cookie(): ?string {
		$cookie = $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] ?? null;
		if ( ! is_string( $cookie ) ) {
			return null;
		}
		$hash = wp_unslash( $cookie );

		return 34 === strlen( $hash ) && preg_match( '/^\$[PH]\$[5-9A-D][0-9A-Za-z.\/]{30}$/', $hash ) === 1 ? $hash : null;
	}

	private function hasher(): \PasswordHash {
		if ( null === $this->hasher ) {
			require_once ABSPATH . WPINC . '/class-phpass.php';
			$this->hasher = new \PasswordHash( 8, true );
		}

		return $this->hasher;
	}

	/** Bounded, memoized phpass verification for one uppercase hex password against $hash. */
	private function check_cookie_hex( string $hex, string $hash ): bool {
		if ( isset( $this->cookieMatch[ $hash ] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			return $this->cookieMatch[ $hash ] === $hex; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
		if ( isset( $this->cookieChecked[ $hash ] ) && array_key_exists( $hex, $this->cookieChecked[ $hash ] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			return $this->cookieChecked[ $hash ][ $hex ]; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
		if ( count( $this->cookieChecked[ $hash ] ?? array() ) >= self::MAX_PASSWORD_HASH_CHECKS ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			return false;
		}
		$raw = hex2bin( $hex );
		if ( false === $raw ) {
			return false;
		}
		++self::$passwordHashChecks; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$matched                              = (bool) $this->hasher()->CheckPassword( $raw, $hash );
		$this->cookieChecked[ $hash ][ $hex ] = $matched; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		if ( $matched ) {
			$this->cookieMatch[ $hash ] = $hex; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}

		return $matched;
	}

	/** @param list<string> $accepted */
	private static function password_predicate( array $accepted ): \SpacePress\SqlPredicate {
		return new \SpacePress\SqlPredicate( 'HEX({a}.post_password) IN (' . implode( ', ', array_fill( 0, count( $accepted ), '?' ) ) . ')', $accepted );
	}

	/** Native REST's password proof belongs only to its collection and explicit viewer, including nested dispatches. */
	public function withReadPassword( string $collection, \SpacePress\Viewer $viewer, ?string $password, callable $read ): mixed {
		$previous           = $this->readPassword; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->readPassword = null === $password ? null : array( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			'collection' => $collection,
			'viewer'     => $viewer,
			'password'   => $password,
		);
		CoreAccess::flush();
		try {
			return $read();
		} finally {
			$this->readPassword = $previous; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			CoreAccess::flush();
		}
	}

	private function password_accepted( string $password, string $collection, \SpacePress\Viewer $viewer ): bool {
		$proof = $this->readPassword; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		if ( null !== $proof && $proof['collection'] === $collection && $proof['viewer']->user === $viewer->user
			&& hash_equals( $password, $proof['password'] ) ) {
			return true;
		}
		// Match WordPress's post-password cookie, without its REST filter borrowing the ambient user's edit authority.
		$hash = self::postpass_cookie();
		if ( null === $hash ) {
			return false;
		}

		return $this->check_cookie_hex( strtoupper( bin2hex( $password ) ), $hash );
	}

	private function build_source( string $collection, bool $includeDeleted = false, bool $use_shadow = false ): Source { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$spec         = $this->schema->collection( $collection );
		$postmeta     = $this->db->wpdb()->postmeta;
		$prefix       = $spec['wp']['metaPrefix'];
		$m            = static fn ( string $col ) => "LEFT JOIN `$postmeta` {j} ON {j}.post_id = {a}.ID AND {j}.meta_key = '" . addslashes( $prefix . $col ) . "'";
		$v            = "NULLIF({j}.meta_value, '')";
		$shadow_table = $use_shadow ? $this->shadow->table( $collection ) : null;
		$shadow_cols  = null !== $shadow_table ? Schema::shadow_columns( $spec ) : array();
		$shadow_join  = null !== $shadow_table
			? 'LEFT JOIN ' . $this->dialect->quote( $shadow_table ) . ' {j} ON {j}.post_id = {a}.ID'
			: '';
		$hydrate_wide = null === $shadow_table && $this->is_wide_meta_collection( $spec );
		$refs         = array();
		foreach ( $spec['columns'] as $col => $def ) {
			$col    = (string) $col;
			$type   = $def['type'];
			$system = $def['system'] ?? false;
			if ( isset( $shadow_cols[ $col ] ) ) {
				$physical     = PostMetaShadow::physical_column( $spec, $col );
				$refs[ $col ] = new ColumnRef(
					'{j}.' . $this->dialect->quote( $physical ),
					$shadow_join,
					'',
					ColumnRef::kindFor( $type ),
					'meta',
				);
				continue;
			}
			if ( $hydrate_wide && $this->isMeta( $spec, $col ) ) {
				$refs[ $col ] = match ( true ) {
					'integer' === $type, 'media' === $type, 'file' === $type => new ColumnRef( 'NULL', $m( $col ), "CAST($v AS SIGNED)", 'scalar' ),
					'real' === $type => new ColumnRef( 'NULL', $m( $col ), "CAST($v AS DECIMAL(30,10))", 'scalar' ),
					'timestamp' === $type => new ColumnRef( 'NULL', $m( $col ), $v, 'scalar' ),
					'date' === $type => new ColumnRef( 'NULL', $m( $col ), $v, 'scalar' ),
					'json' === $type => new ColumnRef( 'NULL', $m( $col ), $v, 'json' ),
					'select' === $type, 'mediaList' === $type => new ColumnRef( 'NULL', $m( $col ), '{j}.meta_value', 'serialized-list' ),
					in_array( $type, array( 'group', 'repeater', 'blocks' ), true ) => new ColumnRef( 'NULL', $m( $col ), "NULLIF(NULLIF({j}.meta_value, ''), '0')", 'json' ),
					default => new ColumnRef( 'NULL', $m( $col ), $v, 'scalar' ),
				};
				continue;
			}
			$refs[ $col ] = match ( true ) {
				$system && in_array( $col, array( 'locale', 'translations' ), true ) => Polylang::ref( $col, $this->db->prefix(), $this->schema->locales()['all'] ?? array() ),
				$col === $spec['primaryKey'] => new ColumnRef( '{a}.ID', '', '', 'scalar' ),
				$col === ( $spec['title'] ?? null ) => new ColumnRef( '{a}.post_title', '', '', 'scalar' ), // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
				$col === ( $spec['content'] ?? null ) => new ColumnRef( '{a}.post_content', '', '', 'scalar' ), // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
				$col === ( $spec['slug'] ?? null ) => new ColumnRef( '{a}.post_name', '', '', 'scalar' ), // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
				$col === ( $spec['excerpt'] ?? null ) => new ColumnRef( "NULLIF({a}.post_excerpt, '')", '', "NULLIF({a}.post_excerpt, '')", 'scalar' ), // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
				$system && 'parent' === $col && ( $spec['hierarchical'] ?? false ) => new ColumnRef( 'NULLIF({a}.post_parent, 0)', '', 'NULLIF({a}.post_parent, 0)', 'scalar' ),
				$system && 'order' === $col && ( $spec['hierarchical'] ?? false ) => new ColumnRef( '{a}.menu_order', '', '{a}.menu_order', 'scalar' ),
				$system && 'status' === $col => new ColumnRef( "CASE {a}.post_status WHEN 'publish' THEN 'published' WHEN 'future' THEN 'scheduled' ELSE 'draft' END", '', '', 'scalar' ),
				$system && 'uid' === $col => new ColumnRef( $v, "LEFT JOIN `$postmeta` {j} ON {j}.post_id = {a}.ID AND {j}.meta_key = '" . self::UID_META . "'", $v, 'scalar' ),
				$system && 'author' === $col => new ColumnRef( 'NULLIF({a}.post_author, 0)', '', 'NULLIF({a}.post_author, 0)', 'scalar' ),
				$system && 'createdAt' === $col => new ColumnRef(
					"CASE WHEN {a}.post_date_gmt <> '0000-00-00 00:00:00' THEN " . $this->dialect->isoTimestamp( '{a}.post_date_gmt' ) . ' ELSE ' . $this->dialect->isoTimestamp( '{a}.post_date' ) . ' END',
					'',
					"CASE WHEN {a}.post_date_gmt <> '0000-00-00 00:00:00' THEN {a}.post_date_gmt ELSE {a}.post_date END",
					'scalar',
				),
				$system && 'updatedAt' === $col => new ColumnRef(
					"CASE WHEN {a}.post_modified_gmt <> '0000-00-00 00:00:00' THEN " . $this->dialect->isoTimestamp( '{a}.post_modified_gmt' ) . ' ELSE ' . $this->dialect->isoTimestamp( '{a}.post_modified' ) . ' END',
					'',
					"CASE WHEN {a}.post_modified_gmt <> '0000-00-00 00:00:00' THEN {a}.post_modified_gmt ELSE {a}.post_modified END",
					'scalar',
				),
				$system && 'deletedAt' === $col => $includeDeleted // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					? new ColumnRef(
						$v,
						"LEFT JOIN `$postmeta` {j} ON {j}.post_id = {a}.ID AND {j}.meta_key = '" . self::DELETED_AT_META . "'",
						'',
						'scalar',
					)
					: new ColumnRef( 'NULL', '', '', 'scalar' ),
				$system && 'deletedBy' === $col => $includeDeleted // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					? new ColumnRef(
						$v,
						"LEFT JOIN `$postmeta` {j} ON {j}.post_id = {a}.ID AND {j}.meta_key = '" . self::DELETED_BY_META . "'",
						"CAST($v AS SIGNED)",
						'scalar',
					)
					: new ColumnRef( 'NULL', '', '', 'scalar' ),
				$system && 'deletedGroup' === $col => $includeDeleted // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					? new ColumnRef(
						$v,
						"LEFT JOIN `$postmeta` {j} ON {j}.post_id = {a}.ID AND {j}.meta_key = '" . self::DELETED_GROUP_META . "'",
						'',
						'scalar',
					)
					: new ColumnRef( 'NULL', '', '', 'scalar' ),
				$system && 'publishedAt' === $col => new ColumnRef(
					"CASE WHEN {a}.post_date_gmt = '0000-00-00 00:00:00' THEN NULL ELSE " . $this->dialect->isoTimestamp( '{a}.post_date_gmt' ) . ' END',
					'',
					"NULLIF({a}.post_date_gmt, '0000-00-00 00:00:00')",
					'scalar',
				),
				'integer' === $type, 'media' === $type, 'file' === $type => new ColumnRef( $v, $m( $col ), "CAST($v AS SIGNED)", 'scalar' ),
				'real' === $type => new ColumnRef( $v, $m( $col ), "CAST($v AS DECIMAL(30,10))", 'scalar' ),
				'timestamp' === $type => new ColumnRef( "CONCAT(REPLACE($v, ' ', 'T'), '.000Z')", $m( $col ), $v, 'scalar' ),
				'date' === $type => new ColumnRef( $this->dialect->isoDate( $v ), $m( $col ), $v, 'scalar' ),
				'json' === $type => new ColumnRef( $v, $m( $col ), '', 'json' ),
				'select' === $type, 'mediaList' === $type => new ColumnRef( $v, $m( $col ), '{j}.meta_value', 'serialized-list' ),
				'refList' === $type => new ColumnRef( 'NULL', '', '', 'serialized-list' ), // read from the join table
				in_array( $type, array( 'group', 'repeater', 'blocks' ), true ) => new ColumnRef( 'NULL', $m( $col ), "NULLIF(NULLIF({j}.meta_value, ''), '0')", 'json' ),
				default => new ColumnRef( $v, $m( $col ), $v, 'scalar' ),
			};
		}

		if ( $spec['localized'] ?? false ) {
			$refs['translationGroup'] = Polylang::ref( 'translationGroup', $this->db->prefix(), array() ); // the group lives in Polylang
		}

		return new Source(
			'`' . $this->db->wpdb()->posts . '`',
			"{a}.post_type = '" . addslashes( $spec['wp']['postType'] ) . "' AND {a}.post_status NOT IN ('trash', 'auto-draft', 'inherit')",
			$refs,
		);
	}

	public function select( string $collection, array $q ): array {
		$rows = $this->db->run( $q['sql'], $q['params'] );
		\SpacePress\Extensions::lookup( $collection, array_column( $rows, $this->schema->collection( $collection )['primaryKey'] ) );

		return $this->finish( $collection, $rows );
	}

	/**
	 * Post-process raw SQL rows into the §3.4 storage form: serialized arrays → JSON lists;
	 * group/repeater/blocks read through SCF (meta cache primed once for the page).
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function finish( string $collection, array $rows, bool $from_shadow = true, bool $meta_hydrated = false ): array {
		if ( array() === $rows ) {
			return array();
		}
		$spec         = $this->schema->collection( $collection );
		$pk           = $spec['primaryKey'];
		$shadow_cols  = $from_shadow && $this->shadow->is_ready( $collection ) ? Schema::shadow_columns( $spec ) : array();
		$hydrate_wide = ! $meta_hydrated && array() === $shadow_cols && $this->is_wide_meta_collection( $spec ) && isset( $rows[0][ $pk ] );
		$lists        = array();
		$nested       = array();
		$wide_cols    = array();
		if ( ! $meta_hydrated ) {
			foreach ( $spec['columns'] as $col => $def ) {
				$col = (string) $col;
				// A read that selected some columns (`columns`) finishes only those.
				if ( isset( $shadow_cols[ $col ] ) ) {
					continue;
				}
				if ( $this->isMeta( $spec, $col ) && array_key_exists( $col, $rows[0] ) ) {
					if ( $hydrate_wide ) {
						$wide_cols[ $col ] = $def;
					} elseif ( 'select' === $def['type'] || 'mediaList' === $def['type'] ) {
						$lists[] = $col;
					} elseif ( in_array( $def['type'], array( 'group', 'repeater', 'blocks' ), true ) ) {
						$nested[] = $col;
					}
				}
			}
		}
		if ( array() !== $wide_cols ) {
			update_meta_cache( 'post', array_column( $rows, $pk ) );
			foreach ( $rows as &$row ) {
				$id = (int) $row[ $pk ];
				foreach ( $wide_cols as $col => $def ) {
					$row[ $col ] = $this->shadow->read_column_from_meta( $spec, $id, $col, $def );
				}
			}
			unset( $row );
		}
		foreach ( $rows as &$row ) {
			foreach ( $lists as $col ) {
				$row[ $col ] = self::serializedToJson( $row[ $col ] ?? null, 'mediaList' === $spec['columns'][ $col ]['type'] );
			}
		}
		unset( $row );
		if ( array() !== $nested ) {
			update_meta_cache( 'post', array_column( $rows, $pk ) );
			++Scf::$io;
			try {
				foreach ( $rows as &$row ) {
					$id = (int) $row[ $pk ];
					foreach ( $nested as $col ) {
						$def = $spec['columns'][ $col ];
						if ( ! metadata_exists( 'post', $id, $spec['wp']['metaPrefix'] . $col ) ) {
							$row[ $col ] = null;
							continue;
						}
						$fieldKey    = $spec['wp']['fieldKeyPrefix'] . $col; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
						$row[ $col ] = Schema::store( $def, Scf::fromScf( $def, get_field( $fieldKey, $id, false ), $fieldKey ) ?? ( 'group' === $def['type'] ? null : array() ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					}
				}
				unset( $row );
			} finally {
				--Scf::$io;
			}
		}

		if ( $this->trashVisible && array_key_exists( 'deletedAt', $rows[0] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			$missing = array();
			foreach ( $rows as $i => $row ) {
				if ( ( $row['deletedAt'] ?? null ) === null && isset( $row[ $pk ] ) ) {
					$missing[ $i ] = (int) $row[ $pk ];
				}
			}
			if ( array() !== $missing ) {
				update_meta_cache( 'post', array_values( $missing ) );
				foreach ( $missing as $i => $id ) {
					$ts = get_post_meta( $id, '_wp_trash_meta_time', true );
					if ( is_numeric( $ts ) && (int) $ts > 0 ) {
						$rows[ $i ]['deletedAt'] = gmdate( 'Y-m-d\TH:i:s.000\Z', (int) $ts );
					}
				}
			}
		}
		$needsGmtCheck = ( array_key_exists( 'createdAt', $rows[0] ) || array_key_exists( 'updatedAt', $rows[0] ) ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			&& ( '' !== (string) get_option( 'timezone_string', '' ) || 0.0 !== (float) get_option( 'gmt_offset', 0 ) );
		if ( $needsGmtCheck ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			$ids = array_values( array_unique( array_map( 'intval', array_column( $rows, $pk ) ) ) );
			if ( array() !== $ids ) {
				$in   = implode( ', ', array_fill( 0, count( $ids ), '?' ) );
				$zero = $this->db->run(
					'SELECT ID, post_date, post_date_gmt, post_modified, post_modified_gmt FROM `' . $this->db->wpdb()->posts . "` WHERE ID IN ($in) AND (post_date_gmt = '0000-00-00 00:00:00' OR post_modified_gmt = '0000-00-00 00:00:00')",
					$ids,
				);
				if ( array() !== $zero ) {
					$byId = array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					foreach ( $zero as $z ) {
						$byId[ (int) $z['ID'] ] = $z; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					}
					foreach ( $rows as &$row ) {
						$z = $byId[ (int) ( $row[ $pk ] ?? 0 ) ] ?? null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
						if ( null === $z ) {
							continue;
						}
						if ( array_key_exists( 'createdAt', $row ) && '0000-00-00 00:00:00' === $z['post_date_gmt'] && '0000-00-00 00:00:00' !== $z['post_date'] ) {
							$row['createdAt'] = str_replace( ' ', 'T', get_gmt_from_date( (string) $z['post_date'] ) ) . '.000Z';
						}
						if ( array_key_exists( 'updatedAt', $row ) && '0000-00-00 00:00:00' === $z['post_modified_gmt'] && '0000-00-00 00:00:00' !== $z['post_modified'] ) {
							$row['updatedAt'] = str_replace( ' ', 'T', get_gmt_from_date( (string) $z['post_modified'] ) ) . '.000Z';
						}
					}
					unset( $row );
				}
			}
		}

		return $rows;
	}

	public static function serializedToJson( mixed $v, bool $ints ): ?string {
		if ( null === $v || '' === $v ) {
			return null;
		}
		$list = is_string( $v ) && is_serialized( $v ) ? @unserialize( $v, array( 'allowed_classes' => false ) ) : ( is_string( $v ) ? json_decode( $v, true ) : $v );
		if ( ! is_array( $list ) ) {
			$list = array( $v );
		}
		$list = array_values( array_filter( $list, static fn ( $x ) => '' !== $x && null !== $x ) );

		return Js::jsonStringify( $ints ? array_map( 'intval', $list ) : array_map( 'strval', $list ) );
	}

	/**
	 * Rows for arbitrary posts (revisions) read through the same mapping as live rows, with
	 * $where (aliases: r = the post) replacing the collection's baseWhere.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function rows_where( string $collection, string $where, array $params ): array {
		$is_revision = str_contains( $where, "'revision'" );
		$src         = $is_revision ? $this->build_source( $collection, false, false ) : $this->source( $collection );
		$spec        = $this->schema->collection( $collection );
		$hydrate_all = $is_revision && $this->is_wide_meta_collection( $spec );
		$select      = array();
		$joins       = array();
		$shared      = array();
		$i           = 0;
		foreach ( $src->columns as $name => $ref ) {
			$name = (string) $name;
			if ( $hydrate_all && $this->isMeta( $spec, $name ) ) {
				$select[] = 'NULL AS ' . $this->dialect->quote( $name );
				continue;
			}
			if ( '' !== $ref->join_key && str_contains( $ref->expr, '{j}' ) ) {
				$alias    = $shared[ $ref->join_key ] ??= 'r_m_' . $ref->join_key;
				$sub      = array(
					'{a}' => 'r',
					'{j}' => $alias,
				);
				$select[] = strtr( $ref->expr, $sub ) . ' AS ' . $this->dialect->quote( $name );
				if ( '' !== $ref->join && ! isset( $joins[ 'k:' . $ref->join_key ] ) ) {
					$joins[ 'k:' . $ref->join_key ] = strtr( $ref->join, $sub );
				}
				continue;
			}
			$sub      = array(
				'{a}' => 'r',
				'{j}' => 'r_m' . $i++,
			);
			$select[] = strtr( $ref->expr, $sub ) . ' AS ' . $this->dialect->quote( $name );
			if ( str_contains( $ref->expr, '{j}' ) ) {
				$joins[] = strtr( $ref->join, $sub );
			}
		}
		$sql  = 'SELECT ' . implode( ', ', $select ) . ' FROM ' . $src->table . ' r ' . implode( ' ', $joins ) . " WHERE $where ORDER BY r.ID DESC";
		$rows = $this->db->run( $sql, $params );
		if ( $hydrate_all && array() !== $rows ) {
			$pk = $spec['primaryKey'];
			update_meta_cache( 'post', array_column( $rows, $pk ) );
			foreach ( $rows as &$row ) {
				$rid = (int) $row[ $pk ];
				foreach ( $spec['columns'] as $col => $def ) {
					$col = (string) $col;
					if ( $this->isMeta( $spec, $col ) ) {
						$row[ $col ] = $this->shadow->read_column_from_meta( $spec, $rid, $col, $def );
					}
				}
			}
			unset( $row );

			return $this->finish( $collection, $rows, false, true );
		}

		return $this->finish( $collection, $rows, ! $is_revision );
	}

	// ================================================================ writes

	public function insert( string $collection, array $values ): int|string {
		$spec = $this->schema->collection( $collection );
		$this->check_unique( $collection, $values, 0 );
		$post = $this->core_post( $spec, $values ) + array(
			'post_type'   => $spec['wp']['postType'],
			'post_status' => 'publish',
			'post_author' => get_current_user_id(),
		);
		$id   = $this->db->core( fn () => $this->with_status( $post, fn ( array $post ) => $this->with_slug( $post, static fn () => wp_insert_post( wp_slash( $post ), true ) ) ) );
		if ( $id instanceof \WP_Error ) {
			throw new \RuntimeException( 'wp_insert_post failed: ' . $id->get_error_message() );
		}
		$id = (int) $id;
		$this->db->touchPost( $id );
		$this->write_meta( $spec, $id, $values );
		$this->shadow->insert_row( $collection, $id, $values, (string) $post['post_status'] );
		if ( isset( $values['locale'] ) && ( $spec['localized'] ?? false ) ) {
			$group = json_decode( (string) ( $values['translations'] ?? '{}' ), true ) ?: array(); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep the existing falsey fallback.
			$this->db->core( fn () => Polylang::assign( $this->db, $id, (string) $values['locale'], $group ) );
		}
		clean_post_cache( $id );

		return $id;
	}

	public function update( string $collection, int|string $pk, array $values ): void {
		$spec = $this->schema->collection( $collection );
		$id   = (int) $pk;
		$this->check_unique( $collection, $values, $id );
		$post = $this->core_post( $spec, $values );
		$this->db->touchPost( $id );
		if ( array() !== $post ) {
			$publishing   = ! in_array( get_post_status( $id ), array( 'publish', 'future', 'private' ), true )
				&& in_array( $post['post_status'] ?? null, array( 'publish', 'future', 'private' ), true );
			$preserveSlug = isset( $spec['slug'] ) && ! array_key_exists( 'post_name', $post ) && ! $publishing; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			if ( $preserveSlug ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				// An omitted/unchanged slug is not input. Native title edits must not repair it
				// against competitors that the caller may not be allowed to read.
				$post['post_name'] = (string) get_post_field( 'post_name', $id, 'raw' );
			}
			$post['ID'] = $id;
			// SpacePress writes the revision itself after the meta is saved (Db::updateOne → revisionWrite);
			// core's own post-update revision would be a second, meta-less one.
			$r = $this->db->core( fn () => $this->without_core_revision( fn () => $this->with_status( $post, fn ( array $post ) => $this->with_slug( $post, static fn () => wp_update_post( wp_slash( $post ), true ), $preserveSlug ) ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			if ( $r instanceof \WP_Error ) {
				throw new \RuntimeException( 'wp_update_post failed: ' . $r->get_error_message() );
			}
		}
		$this->write_meta( $spec, $id, $values );
		$this->shadow->upsert_columns( $collection, $id, $values, isset( $post['post_status'] ) ? (string) $post['post_status'] : null );
		clean_post_cache( $id );
	}

	public function delete( string $collection, int|string $pk ): void {
		$id = (int) $pk;
		$this->db->touchPost( $id );
		$deleted = $this->db->core( static fn () => wp_delete_post( $id, true ) );
		clean_post_cache( $id );
		if ( false === $deleted || get_post( $id ) instanceof \WP_Post ) {
			throw new \RuntimeException( "Could not delete $collection post $id (WordPress refused deletion)" );
		}
		$this->shadow->delete_row( $collection, $id );
	}

	public function softDelete( string $collection, int|string $pk, string $at, ?int $userId, ?string $group ): void { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( defined( 'EMPTY_TRASH_DAYS' ) && ! EMPTY_TRASH_DAYS ) {
			throw new HttpError(
				409,
				'trash_disabled',
				"WordPress Trash is disabled (EMPTY_TRASH_DAYS is 0), so SpacePress refuses to soft-delete $collection rows (wp_trash_post would permanently delete them). Enable Trash or use purge().",
			);
		}
		$spec = $this->schema->collection( $collection );
		$id   = (int) $pk;
		$this->db->touchPost( $id );
		$trashed = $this->db->core(
			static function () use ( $id, $spec ): mixed {
				if ( ( $spec['commerce'] ?? null ) === 'product' && function_exists( 'wc_get_product' ) ) {
					$product = wc_get_product( $id );
					if ( ! $product ) {
						return false;
					}
					$product->delete( false );

					return get_post_status( $id ) === 'trash';
				}

				return wp_trash_post( $id );
			}
		);
		clean_post_cache( $id );
		if ( ! $trashed || get_post_status( $id ) !== 'trash' ) {
			throw new \RuntimeException( "Could not soft-delete $collection post $id (WordPress Trash refused or did not transition status to trash)" );
		}
		$this->db->core(
			static function () use ( $id, $at, $userId, $group ): void { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				update_post_meta( $id, self::DELETED_AT_META, $at );
				if ( null !== $userId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					update_post_meta( $id, self::DELETED_BY_META, (string) $userId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				} else {
					delete_post_meta( $id, self::DELETED_BY_META );
				}
				if ( null !== $group ) {
					update_post_meta( $id, self::DELETED_GROUP_META, $group );
				} else {
					delete_post_meta( $id, self::DELETED_GROUP_META );
				}
			}
		);
		$this->shadow->set_live( $collection, $id, false );
		clean_post_cache( $id );
	}

	public function restore( string $collection, int|string $pk ): void {
		$spec = $this->schema->collection( $collection );
		$id   = (int) $pk;
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			throw HttpError::notFound( "No $collection row with id $id" );
		}
		// Check active-row uniqueness before untrashing (restoring desired slug if WordPress suffixed `__trashed`).
		$check   = array();
		$slugCol = $spec['slug'] ?? null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( null !== $slugCol ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			$desired           = get_post_meta( $id, '_wp_desired_post_slug', true );
			$check[ $slugCol ] = is_string( $desired ) && '' !== $desired // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				? $desired
				: (string) preg_replace( '/__trashed$/', '', (string) $post->post_name );
		}
		$titleCol = $spec['title'] ?? null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( null !== $titleCol && ( $spec['columns'][ $titleCol ]['unique'] ?? false ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			$check[ $titleCol ] = (string) $post->post_title; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		}
		foreach ( $spec['columns'] as $col => $def ) {
			if ( ( $def['unique'] ?? false ) && $this->isMeta( $spec, (string) $col ) ) {
				$val = get_post_meta( $id, $spec['wp']['metaPrefix'] . $col, true );
				if ( '' !== $val && false !== $val && null !== $val ) {
					$check[ (string) $col ] = $val;
				}
			}
		}
		$this->check_unique( $collection, $check, $id );
		$this->db->touchPost( $id );
		$prevStatus = get_post_meta( $id, '_wp_trash_meta_status', true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$untrashed  = $this->db->core(
			static function () use ( $id, $prevStatus ): mixed { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				$filter = static fn ( string $newStatus, int $postId, string $previous ): string => $postId === $id && is_string( $prevStatus ) && '' !== $prevStatus // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				? $prevStatus // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				: ( $postId === $id && '' !== $previous ? $previous : $newStatus ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				add_filter( 'wp_untrash_post_status', $filter, PHP_INT_MAX, 3 );
				try {
					return wp_untrash_post( $id );
				} finally {
					remove_filter( 'wp_untrash_post_status', $filter, PHP_INT_MAX );
				}
			}
		);
		clean_post_cache( $id );
		if ( ! $untrashed || get_post_status( $id ) === 'trash' ) {
			throw new \RuntimeException( "Could not restore $collection post $id from WordPress Trash" );
		}
		$this->db->core(
			static function () use ( $id ): void {
				delete_post_meta( $id, self::DELETED_AT_META );
				delete_post_meta( $id, self::DELETED_BY_META );
				delete_post_meta( $id, self::DELETED_GROUP_META );
			}
		);
		$this->shadow->set_live( $collection, $id, true );
		clean_post_cache( $id );
	}

	/** Core wp_posts fields for the columns present in $values (§4.4). */
	private function core_post( array $spec, array $values ): array {
		$post = array();
		$map  = array();
		foreach ( array(
			'title'   => 'post_title',
			'content' => 'post_content',
			'slug'    => 'post_name',
			'excerpt' => 'post_excerpt',
		) as $designation => $field ) {
			if ( is_string( $spec[ $designation ] ?? null ) && '' !== $spec[ $designation ] ) {
				$map[ $spec[ $designation ] ] = $field;
			}
		}
		foreach ( $map as $col => $field ) {
			if ( array_key_exists( $col, $values ) ) {
				$post[ $field ] = (string) ( $values[ $col ] ?? '' );
			}
		}
		if ( $spec['hierarchical'] ?? false ) {
			if ( array_key_exists( 'parent', $values ) ) {
				$post['post_parent'] = (int) ( $values['parent'] ?? 0 );
			}
			if ( array_key_exists( 'order', $values ) ) {
				$post['menu_order'] = (int) ( $values['order'] ?? 0 );
			}
		}
		if ( array_key_exists( 'author', $values ) && ( $spec['columns']['author']['system'] ?? false ) && null !== $values['author'] ) {
			$post['post_author'] = (int) $values['author'];
		}
		if ( array_key_exists( 'status', $values ) && ( $spec['columns']['status']['system'] ?? false ) ) {
			$post['post_status'] = array(
				'draft'     => 'draft',
				'published' => 'publish',
				'scheduled' => 'future',
			)[ $values['status'] ] ?? 'draft';
		}
		if ( array_key_exists( 'publishedAt', $values ) && ( $spec['columns']['publishedAt']['system'] ?? false ) ) {
			$at = $values['publishedAt'];
			if ( null === $at ) {
				$post['post_date_gmt'] = '0000-00-00 00:00:00';
			} else {
				$gmt                   = substr( (string) $at, 0, 10 ) . ' ' . substr( (string) $at, 11, 8 );
				$post['post_date_gmt'] = $gmt;
				$post['post_date']     = get_date_from_gmt( $gmt );
			}
			$post['edit_date'] = true;
		}

		return $post;
	}

	/** wp_save_post_revision bails when the post type keeps 0 revisions. */
	private function without_core_revision( callable $fn ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		$none = static fn () => 0;
		add_filter( 'wp_revisions_to_keep', $none, PHP_INT_MAX );
		try {
			return $fn();
		} finally {
			remove_filter( 'wp_revisions_to_keep', $none, PHP_INT_MAX );
		}
	}

	/**
	 * SpacePress's status is explicit (§6.1): core turns `publish` with a future date into `future` and
	 * `future` within a minute into `publish`; keep the status SpacePress asked for (or the post already has). Only this write's
	 * postarr (marked with `_sp_status`) is affected, not posts a save hook writes meanwhile.
	 */
	private function with_status( array $post, callable $fn ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		$status = $post['post_status'] ?? ( isset( $post['ID'] ) ? get_post_status( (int) $post['ID'] ) : null );
		if ( ! in_array( $status, array( 'publish', 'future' ), true ) ) {
			return $fn( $post );
		}
		$post['post_status'] = $status;
		$marker              = $post['_sp_status'] = bin2hex( random_bytes( 8 ) ); // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found -- Keep the assignment and its test together.
		$filter              = static function ( array $data, array $postarr, array $unsanitized ) use ( $marker, $status ): array {
			if ( ( $unsanitized['_sp_status'] ?? null ) === $marker ) {
				$data['post_status'] = $status;
			}

			return $data;
		};
		add_filter( 'wp_insert_post_data', $filter, PHP_INT_MAX, 3 );
		try {
			return $fn( $post );
		} finally {
			remove_filter( 'wp_insert_post_data', $filter, PHP_INT_MAX );
		}
	}

	/** Pass the slug through verbatim (SpacePress already checked it is unique in this post type). */
	private function with_slug( array $post, callable $fn, bool $preserveEmpty = false ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP parameter name. Preserve the existing PHP variable name.
		if ( ! isset( $post['post_name'] ) || ( '' === $post['post_name'] && ! $preserveEmpty ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			return $fn();
		}
		// A `wp.posts` kind's slug is WordPress's: it has no unique check of SpacePress's, so core's
		// wp_unique_post_slug makes a taken one unique (`hello-2`), as in the block editor. A kept slug
		// (an update that doesn't change it) is passed through as before.
		$collection = CoreAccess::collection( (string) ( $post['post_type'] ?? get_post_type( (int) ( $post['ID'] ?? 0 ) ) ) );
		$spec       = null === $collection ? null : $this->schema->collection( $collection );
		if ( null !== $spec && isset( $spec['excerpt'] ) && ! $preserveEmpty ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			return $fn();
		}
		$slug   = $post['post_name'];
		$id     = (int) ( $post['ID'] ?? 0 );
		$filter = static fn ( $override, $_slug, $postId ) => $postId === $id ? $slug : $override; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		add_filter( 'pre_wp_unique_post_slug', $filter, 10, 3 );
		try {
			return $fn();
		} finally {
			remove_filter( 'pre_wp_unique_post_slug', $filter );
		}
	}

	private function write_meta( array $spec, int $id, array $values ): void {
		if ( isset( $values['uid'] ) && ( $spec['columns']['uid']['system'] ?? false ) ) {
			$this->db->core( static fn () => update_post_meta( $id, self::UID_META, $values['uid'] ) );
		}
		if ( isset( $values['createdAt'] ) && ( $spec['columns']['createdAt']['system'] ?? false ) ) {
			$this->db->core( static fn () => update_post_meta( $id, self::CREATED_AT_META, (string) $values['createdAt'] ) );
		}
		if ( isset( $values['updatedAt'] ) && ( $spec['columns']['updatedAt']['system'] ?? false ) ) {
			$this->db->core( static fn () => update_post_meta( $id, self::UPDATED_AT_META, (string) $values['updatedAt'] ) );
		}
		++Scf::$io;
		try {
			foreach ( $values as $col => $stored ) {
				$col = (string) $col;
				if ( ! $this->isMeta( $spec, $col ) ) {
					continue;
				}
				$def      = $spec['columns'][ $col ];
				$fieldKey = $spec['wp']['fieldKeyPrefix'] . $col; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				$scf      = Scf::toScf( $def, $stored, $fieldKey ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				$this->db->core( static fn () => update_field( $fieldKey, null === $scf ? null : wp_slash( $scf ), $id ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			}
		} finally {
			--Scf::$io;
		}
	}

	/** True when the column lives in postmeta (an SCF field), not in a wp_posts column. */
	public function isMeta( array $spec, string $col ): bool {
		if ( $col === $spec['primaryKey'] || $col === ( $spec['title'] ?? null ) || $col === ( $spec['content'] ?? null ) || $col === ( $spec['slug'] ?? null ) || $col === ( $spec['excerpt'] ?? null ) ) { // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
			return false;
		}

		// A many-ref's links live in SpacePress's join table, not in postmeta.
		return ! ( $spec['columns'][ $col ]['system'] ?? false ) && ( $spec['columns'][ $col ]['type'] ?? null ) !== 'refList';
	}

	private function is_wide_meta_collection( array $spec ): bool {
		$count = 0;
		foreach ( array_keys( $spec['columns'] ?? array() ) as $col ) {
			if ( $this->isMeta( $spec, (string) $col ) ) {
				++$count;
				if ( $count > self::WIDE_META_THRESHOLD ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * unique() on a post-backed column (§3.5.1): core wp_posts columns (slug, title), system `_sp_uid`,
	 * and un-backfilled legacy meta columns check inside the request transaction. Declared custom meta
	 * columns backed by an active `{prefix}sp__meta_<kind>` shadow table are enforced natively by the
	 * SQL `UNIQUE` index on `{prefix}sp__meta_<kind>`, avoiding unindexed `wp_postmeta` `FOR UPDATE` scans.
	 */
	private function check_unique( string $collection, array $values, int $self ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.selfFound -- Preserve the existing PHP parameter name.
		$spec        = $this->schema->collection( $collection );
		$wpdb        = $this->db->wpdb();
		$live        = "p.post_type = ? AND p.post_status NOT IN ('trash', 'auto-draft', 'inherit') AND p.ID <> ?";
		$shadow_cols = $this->shadow->is_ready( $collection ) ? Schema::shadow_columns( $spec ) : array();
		foreach ( $values as $col => $v ) {
			$col = (string) $col;
			$def = $spec['columns'][ $col ] ?? array();
			if ( null === $v || ! ( $def['unique'] ?? false ) || $col === $spec['primaryKey'] ) {
				continue;
			}
			if ( isset( $shadow_cols[ $col ] ) ) {
				// Enforced atomically by the real SQL UNIQUE index on `{prefix}sp__meta_<kind>`.
				continue;
			}
			$hit = match ( true ) {
				$col === ( $spec['slug'] ?? null ) => $this->db->run( "SELECT p.ID FROM `{$wpdb->posts}` p WHERE p.post_name = ? AND $live LIMIT 1 FOR UPDATE", array( (string) $v, $spec['wp']['postType'], $self ) ), // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
				$col === ( $spec['title'] ?? null ) => $this->db->run( "SELECT p.ID FROM `{$wpdb->posts}` p WHERE p.post_title = ? AND $live LIMIT 1 FOR UPDATE", array( (string) $v, $spec['wp']['postType'], $self ) ), // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
				// A trashed post keeps its uid and can be restored, so it still owns it.
				'uid' === $col && ( $def['system'] ?? false ) => $this->db->run(
					"SELECT m.post_id FROM `{$wpdb->postmeta}` m JOIN `{$wpdb->posts}` p ON p.ID = m.post_id WHERE m.meta_key = ? AND m.meta_value = ? AND p.post_type = ? AND p.post_status NOT IN ('auto-draft', 'inherit') AND p.ID <> ? LIMIT 1 FOR UPDATE",
					array( self::UID_META, (string) $v, $spec['wp']['postType'], $self ),
				),
				default => $this->db->run(
					"SELECT m.post_id FROM `{$wpdb->postmeta}` m JOIN `{$wpdb->posts}` p ON p.ID = m.post_id WHERE m.meta_key = ? AND m.meta_value = ? AND $live LIMIT 1 FOR UPDATE",
					array( $spec['wp']['metaPrefix'] . $col, Scf::metaScalar( $def, $v ), $spec['wp']['postType'], $self ),
				),
			};
			if ( array() !== $hit ) {
				throw new HttpError( 409, 'unique_violation', "A row with this $col already exists", HttpError::seg( $col ) );
			}
		}
	}

	// ================================================================ globals: handled by WpTableStore (options)

	public function globalRead( string $name ): ?array {
		throw new \LogicException( 'globals live in options; CompositeStore routes them to WpTableStore' );
	}

	public function globalWrite( string $name, array $values ): void {
		throw new \LogicException( 'globals live in options; CompositeStore routes them to WpTableStore' );
	}

	// ================================================================ revisions (§4.7): WP revisions + SCF meta

	private const REV_META     = '_sp_rev_meta';
	private const REV_SEQ_META = '_sp_rev_seq';

	public function revisions( string $collection, int|string $pk ): array {
		$rows    = $this->rows_where( $collection, "r.post_type = 'revision' AND r.post_parent = ? AND r.post_name NOT LIKE '%autosave%'", array( (int) $pk ) );
		$entries = array_map( fn ( array $row ) => $this->revision_entry( $collection, (int) $pk, $row ), $rows );
		// Backfill monotonic 1-based version numbers oldest-to-newest for any WP-core-created revision lacking `_sp_rev_meta`.
		$total = count( $entries );
		for ( $i = 0; $i < $total; $i++ ) {
			if ( 0 === $entries[ $i ]['version'] ) {
				$entries[ $i ]['version'] = $total - $i;
			}
		}

		return $entries;
	}

	public function revision( string $collection, int|string $pk, int $revisionId, bool $byVersion = false ): ?array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( $byVersion ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			foreach ( $this->revisions( $collection, $pk ) as $entry ) {
				if ( $entry['version'] === $revisionId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					return $entry;
				}
			}
		}
		$rows = $this->rows_where( $collection, "r.post_type = 'revision' AND r.post_parent = ? AND r.ID = ?", array( (int) $pk, $revisionId ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( array() !== $rows ) {
			$entry = $this->revision_entry( $collection, (int) $pk, $rows[0] );
			if ( 0 === $entry['version'] ) {
				foreach ( $this->revisions( $collection, $pk ) as $listed ) {
					if ( $listed['id'] === $entry['id'] ) {
						$entry['version'] = $listed['version'];
						break;
					}
				}
			}

			return $entry;
		}
		if ( ! $byVersion ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			foreach ( $this->revisions( $collection, $pk ) as $entry ) {
				if ( $entry['version'] === $revisionId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
					return $entry;
				}
			}
		}

		return null;
	}

	/**
	 * A revision post can't hold SpacePress's slug (core names it `<id>-revision-v1`) or status (`inherit`),
	 * so snapshotRevision keeps them in `_sp_system`; revisions saved before it existed fall back
	 * to the parent's current values.
	 */
	private function revision_entry( string $collection, int $pk, array $row ): array {
		$spec   = $this->schema->collection( $collection );
		$rid    = (int) $row[ $spec['primaryKey'] ];
		$post   = get_post( $rid );
		$system = json_decode( (string) get_metadata( 'post', $rid, '_sp_system', true ), true );
		$system = is_array( $system ) ? $system : array();
		$keys   = $this->snapshot_keys( $spec );
		if ( array_diff_key( $keys, $system ) !== array() ) {
			$system += array_intersect_key( $this->rows_where( $collection, 'r.ID = ?', array( $pk ) )[0] ?? array(), $keys );
		}
		$row  = array_replace( $row, array_intersect_key( $system, $keys ) );
		$meta = json_decode( (string) get_metadata( 'post', $rid, self::REV_META, true ), true );
		$meta = is_array( $meta ) ? $meta : array();
		if ( isset( $meta['links'] ) && is_array( $meta['links'] ) ) {
			foreach ( $meta['links'] as $col => $ids ) {
				if ( isset( $spec['columns'][ $col ] ) && 'refList' === $spec['columns'][ $col ]['type'] ) {
					$row[ $col ] = $ids;
				}
			}
		}
		if ( $spec['localized'] ?? false ) { // a revision post has no language: its group is the parent's
			$row['translations'] = Js::jsonStringify( Polylang::group( $pk, $this->schema->locales()['all'] ?? array() ) ?: new \stdClass() ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep the existing falsey fallback.
		}
		$row[ $spec['primaryKey'] ] = $pk;
		$at                         = $post instanceof \WP_Post && '0000-00-00 00:00:00' !== $post->post_date_gmt ? $post->post_date_gmt : $post?->post_date;

		return array(
			'id'              => $rid,
			'version'         => isset( $meta['version'] ) && is_int( $meta['version'] ) ? $meta['version'] : 0,
			'op'              => isset( $meta['op'] ) && is_string( $meta['op'] ) ? $meta['op'] : 'update',
			'at'              => str_replace( ' ', 'T', (string) $at ) . '.000Z',
			'userId'          => $post instanceof \WP_Post && (int) $post->post_author > 0 ? (int) $post->post_author : null,
			'schemaMigration' => isset( $meta['schemaMigration'] ) && is_string( $meta['schemaMigration'] ) && '' !== $meta['schemaMigration'] ? $meta['schemaMigration'] : null,
			'changed'         => isset( $meta['changed'] ) && is_array( $meta['changed'] ) ? array_values( $meta['changed'] ) : null,
			'row'             => $row,
		);
	}

	/** True when the post's row differs from the revision's, ignoring `onUpdate` columns. */
	public function revisionDiffers( string $collection, int $pk, int $revisionId ): bool { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$spec = $this->schema->collection( $collection );
		$live = $this->rows_where( $collection, 'r.ID = ?', array( $pk ) )[0] ?? null;
		$rev  = $this->revision( $collection, $pk, $revisionId )['row'] ?? null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( null === $live || null === $rev ) {
			return true;
		}
		foreach ( $spec['columns'] as $col => $def ) {
			if ( ! isset( $def['onUpdate'] ) && (string) ( $live[ $col ] ?? '' ) !== (string) ( $rev[ $col ] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/** @return array<string, true> the row columns a revision post doesn't carry itself */
	private function snapshot_keys( array $spec ): array {
		$keys = array();
		foreach ( array( 'status', 'publishedAt', 'author', 'createdAt', 'updatedAt', 'deletedAt', 'deletedBy', 'deletedGroup' ) as $col ) {
			if ( $spec['columns'][ $col ]['system'] ?? false ) {
				$keys[ $col ] = true;
			}
		}
		if ( ( $spec['slug'] ?? null ) !== null ) {
			$keys[ $spec['slug'] ] = true;
		}
		if ( $spec['localized'] ?? false ) {
			$keys['locale'] = true; // immutable per row, so a revision's locale is its parent's
		}

		return $keys;
	}

	/** A WP revision of the post as it is now (snapshotRevision fills in its fields, keep-all, §4.7). */
	public function revisionWrite( string $collection, int|string $pk, array $encodedRow, ?int $userId, array $meta = array() ): void { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$id  = (int) $pk;
		$seq = (int) get_metadata( 'post', $id, self::REV_SEQ_META, true );
		if ( $seq <= 0 ) {
			$countRows = $this->db->run( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				"SELECT COUNT(*) AS n FROM `{$this->db->wpdb()->posts}` WHERE post_type = 'revision' AND post_parent = ? AND post_status = 'inherit' AND post_name NOT LIKE '%autosave%'",
				array( $id ),
			);
			$seq       = (int) ( $countRows[0]['n'] ?? 0 ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		}
		$nextVersion = $seq + 1; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$rid         = $this->db->core( static fn () => _wp_put_post_revision( $id ) );
		if ( $rid instanceof \WP_Error || ! $rid ) {
			throw new \RuntimeException( 'Could not save a revision of post ' . $id );
		}
		$rid = (int) $rid;
		$this->db->touchPost( $rid );
		if ( null !== $userId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			$this->db->run( 'UPDATE `' . $this->db->wpdb()->posts . '` SET post_author = ? WHERE ID = ?', array( $userId, $rid ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		}
		$spec  = $this->schema->collection( $collection );
		$links = array();
		foreach ( $spec['columns'] as $col => $def ) {
			if ( ( $def['type'] ?? null ) === 'refList' && array_key_exists( $col, $encodedRow ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				$links[ $col ] = $encodedRow[ $col ]; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			}
		}
		$revMeta = array( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			'version'         => $nextVersion, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			'op'              => (string) ( $meta['op'] ?? 'update' ),
			'schemaMigration' => is_string( $meta['schemaMigration'] ?? null ) ? $meta['schemaMigration'] : null,
			'changed'         => array_key_exists( 'changed', $meta ) && is_array( $meta['changed'] ) ? array_values( $meta['changed'] ) : null,
		);
		if ( array() !== $links ) {
			$revMeta['links'] = $links; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		}
		$this->db->core(
			static function () use ( $id, $rid, $revMeta, $nextVersion ): void { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				update_metadata( 'post', $rid, self::REV_META, wp_slash( Js::jsonStringify( $revMeta ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				update_metadata( 'post', $id, self::REV_SEQ_META, (string) $nextVersion ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			}
		);
		clean_post_cache( $rid );
	}

	/**
	 * `_wp_put_post_revision`, on every save path (SpacePress's, core REST, wp-admin): copy the parent's SCF
	 * meta onto the new revision, plus the columns the revision post can't carry, so every revision
	 * reads back as the full row it was.
	 */
	public function snapshotRevision( string $collection, int $revisionId, int $postId ): void { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$this->db->touchPost( $revisionId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		acf_copy_metadata( $postId, $revisionId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$parent = array_intersect_key( $this->rows_where( $collection, 'r.ID = ?', array( $postId ) )[0] ?? array(), $this->snapshot_keys( $this->schema->collection( $collection ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		update_metadata( 'post', $revisionId, '_sp_system', wp_slash( Js::jsonStringify( $parent ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
	}

	// ================================================================ staged versions ({@see Staged})

	/**
	 * The status of an item's staged revision. Every revision core reads, it reads with status
	 * `inherit`: revision lists, the autosaves route the block editor picks the user's autosave from,
	 * wp-admin's revision screen and its restore, pruning, the "has the post changed" check, the
	 * revision count in REST links and wp-admin's revision upgrade. So none of them sees a staged
	 * version. Deleting the item still deletes it: core deletes a post's revisions by type alone.
	 */
	public const STAGED_STATUS = 'spacepress-staged';

	/**
	 * The post name of an item's one staged revision. It is in core's autosave family, so code that
	 * reads revisions by name alone (`wp_is_post_autosave()`) passes over it too. It is not core's
	 * own slot (`<id>-autosave-v1`), which the editors overwrite per user and delete when they find
	 * it older than the post.
	 */
	public static function stagedName( int $pk ): string {
		return $pk . self::STAGED_SUFFIX;
	}

	/** The id of the item's staged revision, or null when nothing is staged. */
	public function stagedId( int $pk ): ?int {
		return $this->stagedIds( array( $pk ) )[ $pk ] ?? null;
	}

	/**
	 * Staged revisions by item: of $pks, or of every item of $collection.
	 *
	 * @param ?list<int> $pks
	 * @return array<int, int> item id => staged revision id
	 */
	public function stagedIds( ?array $pks, ?string $collection = null ): array {
		$posts = $this->db->wpdb()->posts;
		if ( null === $pks ) {
			$rows = $this->db->run(
				"SELECT r.post_parent, r.ID, r.post_name FROM `$posts` r JOIN `$posts` p ON p.ID = r.post_parent"
				. " WHERE r.post_type = 'revision' AND r.post_name LIKE ? AND p.post_type = ? ORDER BY r.ID",
				array( '%-autosave-staged-v1', $this->schema->collection( (string) $collection )['wp']['postType'] ),
			);
		} elseif ( array() === $pks ) {
			return array();
		} else {
			$rows = $this->db->run(
				"SELECT post_parent, ID, post_name FROM `$posts` WHERE post_type = 'revision' AND post_parent IN ("
				. implode( ', ', array_fill( 0, count( $pks ), '?' ) ) . ') AND post_name IN (' . implode( ', ', array_fill( 0, count( $pks ), '?' ) ) . ') ORDER BY ID',
				array( ...array_map( 'intval', $pks ), ...array_map( self::stagedName( ... ), array_map( 'intval', $pks ) ) ),
			);
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( $row['post_name'] === self::stagedName( (int) $row['post_parent'] ) ) { // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
				$out[ (int) $row['post_parent'] ] = (int) $row['ID'];
			}
		}

		return $out;
	}

	/**
	 * Take the item's row lock for the rest of the transaction and return its staged revision id as
	 * committed now. Stagers, promoters and discarders of one item therefore run one at a time, and
	 * an item never has two staged revisions. A request whose own snapshot is older than what the
	 * lock shows (another request changed the item's post or its staged version first) is a 409 to
	 * retry, never a write on top of what it has not read.
	 */
	public function stagedLock( int $pk ): ?int {
		$read = function ( string $lock ) use ( $pk ): array {
			$posts      = $this->db->wpdb()->posts;
			$postmeta   = $this->db->wpdb()->postmeta;
			$item       = $this->db->run( "SELECT * FROM `$posts` WHERE ID = ?$lock", array( $pk ) );
			$collection = CoreAccess::collection( (string) get_post_type( $pk ) );
			// The item's SpacePress fields live in its meta (and shadow index table when ready): a write of only those leaves the post row as it was.
			$prefix       = $this->db->wpdb()->esc_like( null !== $collection ? ( $this->schema->collection( $collection )['wp']['metaPrefix'] ?? 'sp_' ) : 'sp_' );
			$itemMeta     = $this->db->run( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				"SELECT meta_id, meta_key, meta_value FROM `$postmeta` WHERE post_id = ? AND (meta_key LIKE ? OR meta_key LIKE ?) ORDER BY meta_id$lock",
				array( $pk, $prefix . '%', '\\_' . $prefix . '%' ),
			);
			$shadow_table = null !== $collection && $this->shadow->is_ready( $collection ) ? $this->shadow->table( $collection ) : null;
			$shadow_row   = null !== $shadow_table
				? $this->db->run( "SELECT * FROM `$shadow_table` WHERE post_id = ?$lock", array( $pk ) )
				: array();
			$staged       = $this->db->run( "SELECT * FROM `$posts` WHERE post_parent = ? AND post_type = 'revision' AND post_name = ? ORDER BY ID$lock", array( $pk, self::stagedName( $pk ) ) );
			$meta         = array_map(
				fn ( array $row ): array => $this->db->run(
					"SELECT meta_id, meta_key, meta_value FROM `$postmeta` WHERE post_id = ? ORDER BY meta_id$lock",
					array( (int) $row['ID'] ),
				),
				$staged
			);

			return array( $item, $itemMeta, $shadow_row, $staged, $meta ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		};
		$seen = $read( '' );
		$now  = $read( ' FOR UPDATE' );
		if ( Js::jsonStringify( $seen ) !== Js::jsonStringify( $now ) ) {
			throw new HttpError( 409, 'conflict', 'This item changed while the request ran; read it again and retry' );
		}
		$last = end( $now[3] );

		return false === $last ? null : (int) $last['ID'];
	}

	/**
	 * Write the item's staged revision ($rid, or a new one): the item's row as it is now with
	 * $values, the storage form of every staged field, over it. So the revision always reads back as
	 * the whole row the item would have once promoted, and wp-admin's revision screen compares it
	 * with the live post field by field. Returns the revision id.
	 *
	 * @param array<string, int|float|string|null> $values
	 */
	public function stagedWrite( string $collection, int $pk, ?int $rid, array $values, ?int $userId ): int { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$spec   = $this->schema->collection( $collection );
		$live   = $this->rows_where( $collection, 'r.ID = ?', array( $pk ) )[0] ?? null;
		$parent = get_post( $pk );
		if ( null === $live || ! $parent instanceof \WP_Post ) {
			throw new \RuntimeException( "Post $pk vanished while staging" );
		}
		$row   = array_replace( $live, $values );
		$field = static fn ( string $designation, string $native ): string => is_string( $spec[ $designation ] ?? null ) && '' !== $spec[ $designation ]
			? (string) ( $row[ $spec[ $designation ] ] ?? '' ) : (string) $parent->$native;
		$post  = array(
			'post_type'     => 'revision',
			'post_status'   => self::STAGED_STATUS,
			'post_parent'   => $pk,
			'post_name'     => self::stagedName( $pk ),
			'post_title'    => $field( 'title', 'post_title' ),
			'post_content'  => $field( 'content', 'post_content' ),
			'post_excerpt'  => $field( 'excerpt', 'post_excerpt' ),
			'post_author'   => $userId ?? 0, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			'post_date'     => current_time( 'mysql' ),
			'post_date_gmt' => current_time( 'mysql', true ),
		) + ( null === $rid ? array() : array( 'ID' => $rid ) );
		$id    = $this->db->core( static fn () => null === $rid ? wp_insert_post( wp_slash( $post ), true ) : wp_update_post( wp_slash( $post ), true ) );
		if ( $id instanceof \WP_Error || ! $id ) {
			throw new \RuntimeException( 'Could not save the staged version of post ' . $pk );
		}
		$id = (int) $id;
		$this->db->touchPost( $id );
		$system = Js::jsonStringify( array_intersect_key( $row, $this->snapshot_keys( $spec ) ) );
		$this->db->core(
			static function () use ( $pk, $id, $system ): void {
				acf_copy_metadata( $pk, $id );
				update_metadata( 'post', $id, '_sp_system', wp_slash( $system ) );
			}
		);
		$this->write_meta( $spec, $id, array_diff_key( $values, array( 'uid' => true ) ) );
		clean_post_cache( $id );

		return $id;
	}

	/**
	 * A staged revision that was promoted or discarded becomes an ordinary revision of the item, with
	 * core's name and status: it stays in the item's history and no longer answers as its staged version.
	 */
	public function stagedRetire( int $pk, int $rid ): void {
		$this->db->touchPost( $rid );
		$this->db->run( 'UPDATE `' . $this->db->wpdb()->posts . "` SET post_name = ?, post_status = 'inherit' WHERE ID = ? AND post_parent = ?", array( $pk . '-revision-v1', $rid, $pk ) );
		clean_post_cache( $rid );
	}

	/** WP cron publishes `future` posts (§6.3); reads see the new status through the CASE mapping. */
	public function promoteDue( string $collection, string $nowIso ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		return array();
	}

	public function mapError( \Throwable $e ): \Throwable {
		if ( $e instanceof DbError && 1062 === $e->getCode() ) {
			$key = preg_match( "/for key '(?:[^'.]*\\.)?([^']+)'/", $e->getMessage(), $m ) === 1 ? $m[1] : null;
			if ( null !== $key ) {
				if ( str_ends_with( $key, '__live' ) ) {
					$key = substr( $key, 0, -strlen( '__live' ) );
				}
				if ( str_ends_with( $key, '_unique' ) ) {
					$key = substr( $key, 0, -strlen( '_unique' ) );
				} elseif ( 'PRIMARY' === $key || 'post_id' === $key ) {
					$key = null;
				}
			}

			return new HttpError( 409, 'unique_violation', 'A row with this ' . ( $key ?? 'value' ) . ' already exists', null === $key ? null : HttpError::seg( $key ) );
		}

		return $e;
	}
}
