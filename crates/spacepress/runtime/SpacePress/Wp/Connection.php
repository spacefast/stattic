<?php

declare(strict_types=1);

namespace SpacePress\Wp;

/**
 * The one database connection both WP stores share: WordPress's own `$wpdb` handle, so core writes
 * (`wp_insert_post`, `update_field`, options, cron) and SpacePress's SQL commit or roll back together.
 *
 * Two drivers answer: `mysqli` on MySQL and MariaDB, and the SQLite Database Integration plugin's
 * PDO handle, which translates MySQL to SQLite. Compiled SQL (Sql::select) runs as a real mysqli
 * prepared statement, never through `$wpdb->prepare()` (the §3.5.1 expressions contain `%` in
 * DATE_FORMAT patterns). The SQLite driver has no prepared statements, so there the positional
 * parameters are bound as quoted literals, rows are typed as mysqli types them, and the MySQL
 * functions the translator lacks (JSON_CONTAINS, JSON_OBJECTAGG) are registered on it.
 *
 * On HyperDB / LudicrousDB / Pressable, plain reads route through `$wpdb->db_connect($sql)` so
 * read replicas stay usable and never receive writes; starting a write transaction pins reads to
 * the primary (`send_reads_to_masters()`) and checks the primary handle rather than asserting one
 * immutable `$wpdb->dbh` across replica reads.
 *
 * Nested `transaction()` calls use real SQL `SAVEPOINT` / `ROLLBACK TO SAVEPOINT` / `RELEASE SAVEPOINT`
 * so a caught inner failure rolls back cleanly without poisoning the outer transaction.
 *
 * MySQL can't roll back object caches, so every post, option, term, term meta, object-term
 * relationship and comment touched inside a transaction (or savepoint) is recorded and its cache
 * cleaned when that transaction or savepoint rolls back (§3.3).
 */
final class Connection {

	private int $depth = 0;
	/** The primary database handle the outermost active transaction began on: a primary reconnect replaces it and ends the transaction. */
	private mixed $handle = null;
	/** The last mysqli handle a statement ran on (for ROW_COUNT() and insert_id outside a write tx). */
	private ?\mysqli $lastMysqli = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/**
	 * The outermost transaction is open here but the server has not been told yet ({@see reading()}):
	 * START TRANSACTION goes out before the first statement that is not a plain SELECT, wherever it
	 * comes from. A request that only reads then sends neither it nor COMMIT.
	 */
	private bool $deferred = false;
	/** Set while {@see onTransactionHandle()} runs: reads go to the transaction's own handle. */
	private bool $pinnedRead               = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	private ?\Closure $pendingStorageCheck = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	private ?\Closure $watch               = null;
	private bool $rollbackOnly             = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** True when the server-side transaction itself was lost or aborted (reconnect, failed savepoint recovery), so further SQL could autocommit. */
	private bool $txAborted   = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	private int $savepointSeq = 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** Dataset-aware write hint used to open the active HyperDB transaction handle. */
	private ?string $txHint = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** True while Connection itself is running transaction control SQL (START TRANSACTION / SAVEPOINT / COMMIT / ROLLBACK). */
	private bool $inTxControl = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** Optional error handler isolating post-commit callback failures (e.g. during out-of-transaction job runs). */
	private ?\Closure $afterCommitError = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** Core writes in flight: editor-save hooks ignore posts SpacePress itself is writing (§4.9). */
	private int $busy = 0;
	/**
	 * Active transaction/savepoint frames, outermost at index 0. Each frame owns the callbacks and
	 * touched cache keys recorded at its nesting level so a rolled-back savepoint discards only its
	 * own callbacks and cleans only its own caches.
	 *
	 * @var list<array{
	 *   beforeCommit: list<callable>,
	 *   afterCommit: list<callable>,
	 *   onRollback: list<callable>,
	 *   touchedPosts: array<int, true>,
	 *   touchedOptions: array<string, true>,
	 *   touchedTerms: array<int, array<string, true>>,
	 *   touchedObjects: array<int, array{types: array<string, true>, taxonomies: array<string, true>}>,
	 *   touchedComments: array<int, true>,
	 *   wrotePost: bool,
	 *   wroteTerm: bool,
	 *   wroteComment: bool,
	 * }>
	 */
	private array $frames = array();
	/** Re-entrancy guard while cleaning WordPress caches on rollback. */
	private bool $cleaningCaches = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** Whether the WordPress cache-write listeners are registered on this connection. */
	private bool $watchingCaches = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name.
	/** Rows the last statement changed (SQLite driver; mysqli answers ROW_COUNT() itself). */
	private int $changes = 0;
	/** @var \WeakMap<\PDO, true>|null the SQLite handles that already carry SpacePress's functions */
	private static ?\WeakMap $prepared = null;
	/** @var (\Closure(string): void)|null sees every statement run() is given (tests and measurement); null otherwise */
	public static ?\Closure $observer = null;

	/** @param (\Closure(): void)|null $checkWriteStorage checks the app's MySQL storage before a transaction writes */
	public function __construct( private readonly \wpdb $wpdb, private readonly ?\Closure $checkWriteStorage = null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( $wpdb->dbh instanceof \PDO ) {
			self::prepare_sqlite( $wpdb->dbh );
		}
	}

	/** True on the SQLite Database Integration plugin (WordPress Playground, the fast suites). */
	public function sqlite(): bool {
		return $this->wpdb->dbh instanceof \PDO;
	}

	public function wpdb(): \wpdb {
		return $this->wpdb;
	}

	public function prefix(): string {
		return $this->wpdb->prefix;
	}

	/** `utf8mb4_unicode_ci` on MariaDB and MySQL 5.7, `utf8mb4_0900_ai_ci` on MySQL 8+ (§3.5 `ilike`). */
	public function ciCollation(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		$info = (string) $this->wpdb->db_server_info();
		if ( stripos( $info, 'mariadb' ) !== false ) {
			return 'utf8mb4_unicode_ci';
		}

		return version_compare( (string) $this->wpdb->db_version(), '8.0', '>=' ) ? 'utf8mb4_0900_ai_ci' : 'utf8mb4_unicode_ci';
	}

	// ================================================================ HyperDB / handle routing

	/** True when `$wpdb` is HyperDB, LudicrousDB, or another multi-handle router with primary pinning. */
	private function is_hyperdb(): bool {
		return method_exists( $this->wpdb, 'send_reads_to_masters' );
	}

	/** Pin reads to primary on multi-handle wpdb implementations while a write transaction is active. */
	private function pin_primary(): void {
		if ( $this->is_hyperdb() ) {
			$this->wpdb->send_reads_to_masters();
		}
	}

	/** Default site table name for HyperDB dataset-aware write hints when a query names no table. */
	private function site_posts_table(): string {
		$posts = isset( $this->wpdb->posts ) ? (string) $this->wpdb->posts : '';

		return '' !== $posts ? $posts : $this->wpdb->prefix . 'posts';
	}

	/**
	 * Build a dataset-aware write hint for HyperDB's `db_connect($query)` so non-global site datasets
	 * keep their own writer instead of falling back to `global`.
	 */
	private function write_hint( string $sql = '' ): string {
		if ( preg_match( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql ) === 1 ) {
			return $sql;
		}
		$table = null;
		if ( '' !== $sql && preg_match( '/\b(?:FROM|JOIN|INTO|UPDATE)\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m ) === 1 ) {
			$table = $m[1];
		}
		$table ??= $this->site_posts_table();

		return 'UPDATE `' . $table . '` SET 1 = 1 /* sp:write */';
	}

	/**
	 * Resolve the mysqli handle for $sql. On stock wpdb this is `$this->wpdb->dbh`.
	 * On HyperDB / LudicrousDB, `db_connect($hint)` routes plain reads to replicas safely and
	 * routes writes / locking reads / active write transactions to the dataset's primary handle.
	 */
	private function resolve_mysqli( string $sql, bool $force_write = false ): \mysqli {
		if ( $this->is_hyperdb() && method_exists( $this->wpdb, 'db_connect' ) ) {
			$hint = $force_write || ! self::plain_read( $sql ) ? $this->write_hint( $sql ) : $sql;
			$dbh  = $this->wpdb->db_connect( $hint );
			if ( $dbh instanceof \mysqli ) {
				return $dbh;
			}
		}
		$dbh = $this->wpdb->dbh;
		if ( ! $dbh instanceof \mysqli ) {
			throw new \RuntimeException( 'SpacePress needs WordPress to use the mysqli driver or the SQLite Database Integration plugin' );
		}

		return $dbh;
	}

	/** The current primary handle to compare against `$this->handle` while a write transaction is open. */
	private function active_primary_handle(): mixed {
		if ( $this->sqlite() ) {
			return $this->wpdb->dbh;
		}
		if ( $this->is_hyperdb() && method_exists( $this->wpdb, 'db_connect' ) ) {
			return $this->wpdb->db_connect( $this->txHint ?? $this->write_hint() ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}

		return $this->wpdb->dbh;
	}

	/** Reject application SQL once the server-side transaction is known dead/aborted (e.g. reconnect or failed savepoint recovery) so writes cannot autocommit. */
	private function assert_tx_not_aborted(): void {
		if ( $this->txAborted ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			throw new DbError( 'Cannot execute SQL: the transaction is marked rollback-only', 0 );
		}
	}

	/** Mark the server-side transaction lost/aborted: blocks all subsequent SQL and any commit. */
	private function mark_tx_aborted(): void {
		$this->rollbackOnly = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->txAborted    = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
	}

	/** Verify the transaction's primary connection was not lost and replaced mid-transaction. */
	private function assert_transaction_handle(): void {
		if ( $this->depth > 0 && ! $this->deferred && null !== $this->handle && $this->active_primary_handle() !== $this->handle ) {
			// A reconnect (wpdb retries after a lost connection) ended this transaction on the server:
			// what follows would commit on its own. Refuse it, and the commit.
			$this->mark_tx_aborted();
			throw new DbError( 'the database connection was lost and replaced during the transaction', 2006 );
		}
	}

	// ================================================================ statements

	/**
	 * Run one statement with positional `?` params. Returns rows for result-producing statements,
	 * [] otherwise.
	 *
	 * @param list<int|float|string|null> $params
	 * @return list<array<string, mixed>>
	 */
	public function run( string $sql, array $params = array() ): array {
		return $this->execute_statement( $sql, $params, false, null );
	}

	/**
	 * Run a read or DDL-check statement on the primary writer handle for `$table_hint` on HyperDB
	 * (or the current handle on stock wpdb / SQLite), avoiding stale read-replica observations right
	 * after DDL or writes.
	 *
	 * @param list<int|float|string|null> $params
	 * @return list<array<string, mixed>>
	 */
	public function run_on_primary( string $sql, array $params = array(), ?string $table_hint = null ): array {
		return $this->execute_statement( $sql, $params, true, $table_hint );
	}

	/**
	 * @param list<int|float|string|null> $params
	 * @return list<array<string, mixed>>
	 */
	private function execute_statement( string $sql, array $params, bool $force_primary, ?string $table_hint ): array {
		$this->assert_tx_not_aborted();
		$this->assert_transaction_handle();
		if ( ! $this->checkingLeases && array() !== $this->heldLeases ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
			$this->assertLeases();
		}
		$this->before_statement( $sql );
		if ( null !== self::$observer ) {
			( self::$observer )( $sql );
		}
		$values = array_map( static fn ( $v ) => is_float( $v ) ? \SpacePress\Js::numStr( $v ) : $v, array_values( $params ) );
		$dbh    = $this->wpdb->dbh;
		if ( $dbh instanceof \PDO ) {
			return $this->run_sqlite( $dbh, $sql, $values );
		}
		$values   = array_map( static fn ( $v ) => $v instanceof Bytes ? $v->value : $v, $values );
		$hint_sql = null !== $table_hint && '' !== $table_hint
			? 'UPDATE `' . str_replace( '`', '``', $table_hint ) . '` SET 1 = 1 /* sp:write */'
			: $sql;
		if ( $this->depth > 0 && ! $this->deferred && $this->handle instanceof \mysqli ) {
			if ( $this->pinnedRead && self::plain_read( $sql ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
				// Only plain reads: a write or locking read keeps the dataset check below.
				$mysqli = $this->handle;
			} elseif ( $this->is_hyperdb() ) {
				$writer = $this->resolve_mysqli( $hint_sql, true );
				if ( $writer !== $this->handle ) {
					if ( ! self::plain_read( $sql ) ) {
						throw new DbError( 'cross-dataset write cannot run inside an active transaction on another HyperDB handle', 0 );
					}
					$mysqli = $force_primary ? $writer : $this->resolve_mysqli( $sql, false );
				} else {
					$mysqli = $this->handle;
				}
			} else {
				$mysqli = $this->handle;
			}
		} else {
			$mysqli = $this->resolve_mysqli( $force_primary ? $hint_sql : $sql, $force_primary );
		}
		$this->lastMysqli = $mysqli; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$stmt             = $mysqli->prepare( $sql );
		if ( false === $stmt ) {
			throw new DbError( $mysqli->error . ' [' . $sql . ']', $mysqli->errno );
		}
		try {
			if ( ! $stmt->execute( array() === $values ? null : $values ) ) {
				throw new DbError( $stmt->error, $stmt->errno );
			}
			$result = $stmt->get_result();

			return false === $result ? array() : $result->fetch_all( MYSQLI_ASSOC );
		} finally {
			$stmt->close();
		}
	}

	/**
	 * Inline positional `?` parameters into SQL for WordPress query filters (`posts_clauses`,
	 * `terms_clauses`, `pre_user_query`) that pass a complete SQL string to `$wpdb->query()`.
	 * Skips single-quoted, double-quoted, and backtick-quoted spans so literal `?` characters are
	 * never replaced, and uses `$wpdb->prepare('%s', ...)` for strings so `%` escapes match `$wpdb`.
	 *
	 * @param list<int|float|string|Bytes|null> $params
	 */
	public function inlineParams( string $sql, array $params ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( array() === $params ) {
			return $sql;
		}
		$out = '';
		$len = strlen( $sql );
		$i   = 0;
		$at  = 0;
		$p   = 0;
		while ( $i < $len ) {
			$ch = $sql[ $i ];
			if ( '\'' === $ch || '"' === $ch || '`' === $ch ) {
				$quote = $ch;
				++$i;
				while ( $i < $len ) {
					if ( '`' !== $quote && '\\' === $sql[ $i ] && $i + 1 < $len ) {
						$i += 2;
						continue;
					}
					if ( $sql[ $i ] === $quote ) {
						if ( $i + 1 < $len && $sql[ $i + 1 ] === $quote ) {
							$i += 2;
							continue;
						}
						++$i;
						break;
					}
					++$i;
				}
				continue;
			}
			if ( '?' === $ch ) {
				if ( ! array_key_exists( $p, $params ) ) {
					throw new DbError( "statement has more placeholders than parameters [$sql]", 0 );
				}
				$out .= substr( $sql, $at, $i - $at ) . $this->quote_literal( $params[ $p++ ] );
				$at   = $i + 1;
			}
			++$i;
		}
		if ( $p !== count( $params ) ) { // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
			throw new DbError( "statement has fewer placeholders than parameters [$sql]", 0 );
		}

		return $out . substr( $sql, $at );
	}

	private function quote_literal( mixed $value ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( is_float( $value ) ) {
			return \SpacePress\Js::numStr( $value );
		}
		if ( $value instanceof Bytes ) {
			return "X'" . bin2hex( $value->value ) . "'";
		}

		return (string) $this->wpdb->prepare( '%s', (string) $value );
	}

	/**
	 * The SQLite driver translates one MySQL statement at a time and has no prepared statements:
	 * parameters go in as quoted literals. Numeric columns come back typed as mysqli types them.
	 *
	 * @param list<int|string|null> $values
	 * @return list<array<string, mixed>>
	 */
	private function run_sqlite( \PDO $dbh, string $sql, array $values ): array {
		$tokens  = self::tokens( $dbh, $sql );
		$literal = self::interpolate( $sql, $tokens, $values, $dbh );
		$words   = array_map( static fn ( object $t ): string => strtoupper( $t->get_bytes() ), array_slice( $tokens, 0, 2 ) );
		$ddl     = ! $dbh->inTransaction() && $words === array( 'ALTER', 'TABLE' ); // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
		if ( $ddl && method_exists( $dbh, 'get_sqlite_pdo' ) ) {
			// The driver runs ALTER TABLE as drop-and-recreate inside its own transaction, where SQLite
			// ignores `PRAGMA foreign_keys = OFF`: the DROP would cascade into child rows. Migrations
			// run outside SpacePress transactions (as on MySQL, where DDL commits), so the statement runs
			// with the pragma off inside a transaction of ours, and commits only when every foreign
			// key still holds: a constraint added over orphan rows fails as it does on MySQL.
			return $this->alter_sqlite( $dbh, $dbh->get_sqlite_pdo(), $literal, $sql );
		}
		try {
			$stmt = $dbh->query( $literal, \PDO::FETCH_ASSOC ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- The SQLite adapter uses PDO driver metadata.
		} catch ( \PDOException $e ) {
			throw self::sqlite_error( $e, $sql );
		}

		return $this->collect( $stmt, $sql );
	}

	private function alter_sqlite( \PDO $dbh, \PDO $raw, string $literal, string $sql ): array {
		// The transaction is opened through the driver, which tracks it itself before PHP 8.4; the
		// check and the pragma go to SQLite directly.
		$raw->exec( 'PRAGMA foreign_keys = OFF' );
		try {
			$dbh->query( 'START TRANSACTION' );
			try {
				$stmt   = $dbh->query( $literal, \PDO::FETCH_ASSOC ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- The SQLite adapter uses PDO driver metadata.
				$broken = $raw->query( 'PRAGMA foreign_key_check' )->fetchAll( \PDO::FETCH_ASSOC ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- The SQLite adapter uses PDO driver metadata.
				if ( array() !== $broken ) {
					$dbh->query( 'ROLLBACK' );
					$tables = array_unique( array_map( static fn ( array $r ): string => (string) $r['table'] . ' -> ' . (string) $r['parent'], $broken ) );
					throw new DbError( 'Cannot add or update a child row: a foreign key constraint fails (' . implode( ', ', $tables ) . ")  [$sql]", 1452 );
				}
				$dbh->query( 'COMMIT' );
			} catch ( \PDOException $e ) {
				if ( $dbh->inTransaction() ) {
					$dbh->query( 'ROLLBACK' );
				}
				throw self::sqlite_error( $e, $sql );
			}
		} finally {
			$raw->exec( 'PRAGMA foreign_keys = ON' );
		}

		return $this->collect( $stmt, $sql );
	}

	/**
	 * The statement's tokens as the driver's own MySQL lexer reads them (whitespace and comments
	 * dropped, executable comments gated by the version the driver emulates, quoting and escapes as
	 * MySQL's): the one reading of the SQL that agrees with what the driver will execute.
	 *
	 * @return list<object> WP_MySQL_Token objects with `id`, `start`, `length` and `get_bytes()`
	 */
	private static function tokens( \PDO $dbh, string $sql ): array {
		if ( ! method_exists( $dbh, 'create_parser' ) ) {
			throw new DbError( "the SQLite driver has no MySQL parser [$sql]", 0 );
		}
		$parser   = $dbh->create_parser( $sql );
		$property = new \ReflectionProperty( $parser, 'tokens' );
		$tokens   = (array) $property->getValue( $parser );
		// EOF closes the list; a null token mid-stream is input the lexer could not read.
		$last = end( $tokens );
		if ( false !== $last && -1 === (int) $last->id ) {
			array_pop( $tokens );
		}

		return array_values( $tokens );
	}

	/**
	 * The statement with its positional parameters as literals, one per `?` token. Strings are
	 * quoted; `Bytes` become `X'…'`, so a binary column compares byte for byte (a text literal never
	 * equals a BLOB in SQLite).
	 *
	 * @param list<object> $tokens
	 * @param list<int|string|Bytes|null> $values
	 */
	private static function interpolate( string $sql, array $tokens, array $values, \PDO $dbh ): string {
		$out = '';
		$at  = 0;
		$i   = 0;
		foreach ( $tokens as $token ) {
			if ( (int) $token->id !== \WP_MySQL_Lexer::PARAM_MARKER ) { // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
				continue;
			}
			if ( ! array_key_exists( $i, $values ) ) {
				throw new DbError( "statement has more placeholders than parameters [$sql]", 0 );
			}
			$v    = $values[ $i++ ];
			$out .= substr( $sql, $at, $token->start - $at ) . match ( true ) {
				null === $v => 'NULL',
				is_int( $v ) => (string) $v,
				$v instanceof Bytes => "X'" . bin2hex( $v->value ) . "'",
				default => $dbh->quote( (string) $v ),
			};
			$at = $token->start + $token->length;
		}
		if ( $i !== count( $values ) ) { // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
			throw new DbError( "statement has fewer placeholders than parameters [$sql]", 0 );
		}

		return $out . substr( $sql, $at );
	}

	/** Rows of a statement, numeric columns typed as mysqli types them. */
	private function collect( \PDOStatement|false $stmt, string $sql ): array {
		if ( false === $stmt ) {
			throw new DbError( "statement failed [$sql]", 0 );
		}
		$this->changes = $stmt->rowCount();
		$rows          = $stmt->fetchAll();
		$ints          = $floats = array(); // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found -- Keep the assignment and its test together.
		for ( $c = 0, $n = $stmt->columnCount(); $c < $n; $c++ ) {
			$meta   = $stmt->getColumnMeta( $c ) ?: array(); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep the existing falsey fallback.
			$native = strtoupper( (string) ( $meta['native_type'] ?? '' ) );
			if ( ( $meta['pdo_type'] ?? null ) === \PDO::PARAM_INT ) { // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- The SQLite adapter uses PDO driver metadata.
				$ints[] = $meta['name'];
			} elseif ( 'DOUBLE' === $native || 'FLOAT' === $native ) {
				$floats[] = $meta['name'];
			}
		}
		if ( array() !== $ints || array() !== $floats ) {
			foreach ( $rows as &$row ) {
				foreach ( $ints as $col ) {
					if ( is_string( $row[ $col ] ?? null ) && preg_match( '/^-?\d+$/D', $row[ $col ] ) === 1 ) {
						$row[ $col ] = (int) $row[ $col ];
					}
				}
				foreach ( $floats as $col ) {
					if ( is_string( $row[ $col ] ?? null ) && is_numeric( $row[ $col ] ) ) {
						$row[ $col ] = (float) $row[ $col ];
					}
				}
			}
			unset( $row );
		}

		return $rows;
	}

	/**
	 * A translator error as the MySQL error SpacePress's stores map (`WpTableStore::mapError` reads the
	 * errno and the key or column name): duplicates are 1062, broken references 1451, missing
	 * required values 1048.
	 */
	private static function sqlite_error( \PDOException $e, string $sql ): DbError {
		$message = $e->getMessage();
		if ( preg_match( '/UNIQUE constraint failed: (.+)$/', $message, $m ) === 1 ) {
			$columns = array_map( static fn ( string $c ): string => substr( $c, strrpos( $c, '.' ) + 1 ), explode( ', ', trim( $m[1] ) ) );

			return new DbError( "Duplicate entry for key '" . implode( '_', $columns ) . "'", 1062 );
		}
		if ( str_contains( $message, 'FOREIGN KEY constraint failed' ) ) {
			return new DbError( 'Cannot add or update a child row: a foreign key constraint fails', 1451 );
		}
		if ( preg_match( '/NOT NULL constraint failed: [^.]+\.(\S+)/', $message, $m ) === 1 ) {
			return new DbError( "Column '{$m[1]}' cannot be null", 1048 );
		}

		return new DbError( $message . ' [' . $sql . ']', is_numeric( $e->getCode() ) ? (int) $e->getCode() : 0 );
	}

	/**
	 * MySQL functions SpacePress's SQL uses that the SQLite translator doesn't provide, on its PDO handle.
	 * Registered once per handle: every Connection over the same `$wpdb` shares it.
	 */
	private static function prepare_sqlite( \PDO $driver ): void {
		$pdo              = method_exists( $driver, 'get_sqlite_pdo' ) ? $driver->get_sqlite_pdo() : $driver;
		self::$prepared ??= new \WeakMap();
		if ( isset( self::$prepared[ $pdo ] ) ) {
			return;
		}
		self::$prepared[ $pdo ] = true;
		// PHP 8.4 moved the SQLite extensions onto Pdo\Sqlite, and 8.5 deprecates them on PDO; the plugin
		// still constructs a plain PDO, whose only way to add functions is the deprecated pair (silenced).
		$native = $pdo instanceof \Pdo\Sqlite;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve registration through the deprecated API for legacy PDO connections.
		$function = static fn ( string $name, callable $fn, int $args ): bool => $native ? $pdo->createFunction( $name, $fn, $args ) : @$pdo->sqliteCreateFunction( $name, $fn, $args );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Universal.NamingConventions.NoReservedKeywordParameterNames.finalFound -- Preserve registration through the deprecated API for legacy PDO connections.
		$aggregate = static fn ( string $name, callable $step, callable $final, int $args ): bool => $native ? $pdo->createAggregate( $name, $step, $final, $args ) : @$pdo->sqliteCreateAggregate( $name, $step, $final, $args );
		// JSON_CONTAINS(doc, candidate): a list contains the candidate as one element; a scalar equals it.
		$function(
			'JSON_CONTAINS',
			static function ( ?string $doc, ?string $candidate ): ?int {
				if ( null === $doc || null === $candidate ) {
					return null;
				}
				$haystack = json_decode( $doc, true );
				$needle   = json_decode( $candidate, true );

				return (int) ( is_array( $haystack ) && array_is_list( $haystack ) ? in_array( $needle, $haystack, true ) : $haystack === $needle );
			},
			2
		);
		// SUBSTRING_INDEX(str, delim, count): the part before the count-th delimiter, or after the
		// |count|-th from the end when count is negative (the media view's file name from its path).
		$function(
			'SUBSTRING_INDEX',
			static function ( ?string $str, ?string $delim, ?int $count ): ?string {
				if ( null === $str || null === $delim || null === $count ) {
					return null;
				}
				if ( '' === $delim || 0 === $count ) {
					return '';
				}
				$parts = explode( $delim, $str );
				if ( abs( $count ) >= count( $parts ) ) {
					return $str;
				}

				return implode( $delim, $count > 0 ? array_slice( $parts, 0, $count ) : array_slice( $parts, $count ) );
			},
			3
		);
		// SP_ILIKE(str, pattern): `ilike` with Unicode case folding (SQLite's LIKE folds ASCII only;
		// the MySQL collations fold Unicode). LIKE's `%` and `_`, and `\\` escaping the next character.
		$function(
			'SP_ILIKE',
			static function ( ?string $str, ?string $pattern ): ?int {
				if ( null === $str || null === $pattern ) {
					return null;
				}
				$regex = '';
				for ( $i = 0, $n = mb_strlen( $pattern, 'UTF-8' ); $i < $n; $i++ ) {
					$c      = mb_substr( $pattern, $i, 1, 'UTF-8' );
					$regex .= match ( $c ) {
						'%' => '.*',
						'_' => '.',
						// `\\x` is a literal x; a trailing backslash is itself (as MySQL reads it).
						'\\' => preg_quote( $i + 1 < $n ? mb_substr( $pattern, ++$i, 1, 'UTF-8' ) : '\\', '~' ),
						default => preg_quote( $c, '~' ),
					};
				}

				return (int) ( preg_match( "~\\A$regex\\z~usi", $str ) === 1 );
			},
			2
		);
		// SP_WORD_PREFIX(text, term): 1 when a word of the text starts with the term, ignoring case
		// as the MySQL collations do. The search index's match where MySQL would use FULLTEXT, which
		// the translator accepts as a key but has no MATCH ... AGAINST for (Search\Storage::match).
		$function(
			'SP_WORD_PREFIX',
			static function ( ?string $text, ?string $term ): ?int {
				if ( null === $text || null === $term ) {
					return null;
				}

				return (int) ( preg_match( '~(?<![\p{L}\p{N}])' . preg_quote( $term, '~' ) . '~ui', $text ) === 1 );
			},
			2
		);
		// JSON_OBJECTAGG(key, value): a JSON object over the group, NULL for an empty group (as MySQL).
		// Values keep their storage class: an integer column is a number, a text key that looks
		// numeric stays a string, as MySQL types them.
		$aggregate(
			'JSON_OBJECTAGG',
			static function ( ?array $context, int $rows, mixed $key, mixed $value ): array {
				$context ??= array();
				if ( null !== $key ) {
					$context[ (string) $key ] = $value;
				}

				return $context;
			},
			static fn ( ?array $context, int $rows ): ?string => null === $context ? null : \SpacePress\Json::encode( (object) $context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			2,
		);
	}

	/** Rows changed by the last statement on this connection (0 for an ignored insert or update). */
	public function changes(): int {
		if ( $this->sqlite() ) {
			return $this->changes;
		}
		$mysqli = $this->handle instanceof \mysqli ? $this->handle : ( $this->lastMysqli ?? $this->resolve_mysqli( 'UPDATE', true ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$result = $mysqli->query( 'SELECT ROW_COUNT() AS n' );
		if ( ! $result instanceof \mysqli_result ) {
			return 0;
		}
		try {
			$row = $result->fetch_assoc();

			return (int) ( $row['n'] ?? 0 );
		} finally {
			$result->free();
		}
	}

	/** @var array<string, true> connections/prefixes where `{prefix}sp__locks` has already been ensured */
	private array $locksReady = array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name style.
	/** @var array<string, array{table: string, owner: string, ttl: int, expires: int, lost: bool, mysql_lock: bool, mysql_handle: ?\mysqli, mysql_conn_id: int}> active leases held on this connection */
	private array $heldLeases    = array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name style.
	private bool $checkingLeases = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Preserve the existing PHP property name style.

	/**
	 * Hold a site-wide (or network-wide) named lock while $fn runs using an atomic DB lease row in
	 * `{prefix}sp__locks` (or `{base_prefix}sp__locks` for network locks), paired with MySQL's
	 * session-scoped `GET_LOCK()` when supported so rolling upgrades exclude older workers and
	 * in-flight MySQL DDL cannot be preempted while the session remains open.
	 * Waits up to $seconds. Throws LockBusy only for contention or lost lease; infrastructure failures
	 * remain RuntimeExceptions. Active leases are fenced and renewed while held; once a lease is lost,
	 * subsequent SQL in the callback is rejected until its finally block exits.
	 */
	public function locked( string $name, int $seconds, callable $fn, int $leaseSeconds = 120, bool $network = false ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP parameter name.
		$use_base = $network || str_starts_with( $name, 'spacepress-network:' );
		$prefix   = $use_base && isset( $this->wpdb->base_prefix ) && '' !== (string) $this->wpdb->base_prefix
			? (string) $this->wpdb->base_prefix
			: $this->prefix();
		$table    = $prefix . 'sp__locks';
		$this->ensure_locks_table( $table );
		$owner         = bin2hex( random_bytes( 16 ) );
		$max_exec      = (int) ini_get( 'max_execution_time' );
		$ttl           = max( $leaseSeconds, $seconds + 60, $max_exec > 0 ? $max_exec + 60 : 0, 120 ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$deadline      = microtime( true ) + max( 0, $seconds );
		$acquired      = false;
		$mysql_lock    = false;
		$mysql_handle  = null;
		$mysql_conn_id = 0;
		$try_mysql     = ! $this->sqlite();
		$expires       = 0;
		while ( true ) {
			$got_mysql = false;
			if ( $try_mysql ) {
				try {
					$wait = max( 0, (int) ceil( $deadline - microtime( true ) ) );
					$rows = $this->run( 'SELECT GET_LOCK(?, ?) AS got, CONNECTION_ID() AS cid', array( $name, $wait ) );
					$got  = $rows[0]['got'] ?? null;
					if ( null === $got ) {
						$try_mysql = false;
					} elseif ( 1 !== (int) $got ) {
						if ( 0 === $wait || microtime( true ) >= $deadline ) {
							throw new LockBusy( 'another request is still applying migrations; try again shortly' );
						}
						usleep( 50_000 );
						continue;
					} else {
						$got_mysql     = true;
						$mysql_handle  = $this->lastMysqli; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
						$mysql_conn_id = (int) ( $rows[0]['cid'] ?? 0 );
					}
				} catch ( DbError ) {
					// Proxies or clusters (e.g. Galera / Vitess) that forbid GET_LOCK fall back to the DB lease row.
					$try_mysql = false;
				}
			}
			$now     = time();
			$expires = $now + $ttl;
			try {
				$this->run( "DELETE FROM `$table` WHERE `name` = ? AND `expires_at` <= ?", array( $name, $now ) );
				$this->run(
					"INSERT INTO `$table` (`name`, `owner`, `acquired_at`, `expires_at`) VALUES (?, ?, ?, ?)",
					array( $name, $owner, $now, $expires )
				);
				$acquired   = true;
				$mysql_lock = $got_mysql;
				break;
			} catch ( DbError $e ) {
				if ( $got_mysql ) {
					$this->release_mysql_lock( $name );
					$mysql_handle  = null;
					$mysql_conn_id = 0;
				}
				$message    = $e->getMessage();
				$contention = 1062 === $e->getCode()
					|| ( $this->sqlite() && ( str_contains( $message, 'database is locked' ) || str_contains( $message, 'database table is locked' ) ) );
				if ( ! $contention ) {
					throw new \RuntimeException( "cannot acquire lock $name: " . $message, 0, $e );
				}
				if ( microtime( true ) >= $deadline ) {
					throw new LockBusy( 'another request is still applying migrations; try again shortly' );
				}
				usleep( 50_000 );
			}
		}
		$this->heldLeases[ $name ] = array( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
			'table'         => $table,
			'owner'         => $owner,
			'ttl'           => $ttl,
			'expires'       => $expires,
			'lost'          => false,
			'mysql_lock'    => $mysql_lock,
			'mysql_handle'  => $mysql_lock ? $mysql_handle : null,
			'mysql_conn_id' => $mysql_lock ? $mysql_conn_id : 0,
		);
		try {
			return $fn();
		} finally {
			if ( $acquired ) {
				unset( $this->heldLeases[ $name ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
				$prev_checking        = $this->checkingLeases; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
				$this->checkingLeases = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
				try {
					$this->run( "DELETE FROM `$table` WHERE `name` = ? AND `owner` = ?", array( $name, $owner ) );
				} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A lost connection or dropped table lets the lease expire safely.
				} finally {
					if ( $mysql_lock ) {
						$this->release_mysql_lock( $name );
					}
					$this->checkingLeases = $prev_checking; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
				}
			}
		}
	}

	private function release_mysql_lock( string $name ): void {
		$prev_checking        = $this->checkingLeases; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
		$this->checkingLeases = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
		try {
			$this->run( 'SELECT RELEASE_LOCK(?)', array( $name ) );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Connection disconnect releases MySQL locks automatically.
		} finally {
			$this->checkingLeases = $prev_checking; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
		}
	}

	/**
	 * Verify and atomically renew every active lease held on this connection.
	 * Renews only while the lease row is still owned and unexpired (`expires_at > now`) without
	 * inflating expiry past `now + ttl`. Once a lease is marked lost, subsequent SQL is rejected
	 * until its enclosing `locked()` callback exits.
	 */
	public function assertLeases( bool $force = false ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name style.
		if ( $this->checkingLeases || array() === $this->heldLeases ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
			return;
		}
		foreach ( $this->heldLeases as $name => $lease ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
			if ( ! empty( $lease['lost'] ) ) {
				throw new LockBusy( "lost lock lease $name; another worker may have taken over" );
			}
		}
		$now = time();
		if ( $this->inTransaction() ) {
			foreach ( $this->heldLeases as $name => $lease ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
				if ( $now >= $lease['expires'] ) {
					$this->heldLeases[ $name ]['lost'] = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
					throw new LockBusy( "lost lock lease $name; another worker may have taken over" );
				}
			}

			return;
		}
		$this->checkingLeases = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
		try {
			foreach ( $this->heldLeases as $name => $lease ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
				$renew_at = $lease['expires'] - intdiv( $lease['ttl'], 2 );
				if ( ! $force && $now < $renew_at ) {
					continue;
				}
				$table       = $lease['table'];
				$new_expires = $now + $lease['ttl'];
				if ( $new_expires > $lease['expires'] ) {
					$this->run(
						"UPDATE `$table` SET `expires_at` = ? WHERE `name` = ? AND `owner` = ? AND `expires_at` > ?",
						array( $new_expires, $name, $lease['owner'], $now )
					);
					if ( 1 !== $this->changes() ) {
						if ( ! $this->renew_expired_if_named_lock_held( $name, $lease, $table, $new_expires ) ) {
							$this->heldLeases[ $name ]['lost'] = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
							throw new LockBusy( "lost lock lease $name; another worker may have taken over" );
						}
					}
					$this->heldLeases[ $name ]['expires'] = $new_expires; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
				} else {
					$suffix = $this->sqlite() ? '' : ' FOR UPDATE';
					$rows   = $this->run(
						"SELECT 1 AS ok FROM `$table` WHERE `name` = ? AND `owner` = ? AND `expires_at` > ? LIMIT 1$suffix",
						array( $name, $lease['owner'], $now )
					);
					if ( array() === $rows ) {
						$renewed_expires = max( $new_expires, $lease['expires'] );
						if ( ! $this->renew_expired_if_named_lock_held( $name, $lease, $table, $renewed_expires ) ) {
							$this->heldLeases[ $name ]['lost'] = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
							throw new LockBusy( "lost lock lease $name; another worker may have taken over" );
						}
						$this->heldLeases[ $name ]['expires'] = $renewed_expires; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
					}
				}
			}
		} finally {
			$this->checkingLeases = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
		}
	}

	/**
	 * Renew an expired lease row ONLY when the exact same MySQL writer session still holds the
	 * session-scoped GET_LOCK($name) AND the lease row in sp__locks still belongs to this worker.
	 * Never allows an expired lease alone to authorize a checkpoint.
	 *
	 * @param array{table: string, owner: string, ttl: int, expires: int, lost: bool, mysql_lock: bool, mysql_handle: ?\mysqli, mysql_conn_id: int} $lease
	 */
	private function renew_expired_if_named_lock_held( string $name, array $lease, string $table, int $new_expires ): bool {
		if ( ! $this->holds_mysql_named_lock( $name, $lease ) ) {
			return false;
		}
		$this->run(
			"UPDATE `$table` SET `expires_at` = ? WHERE `name` = ? AND `owner` = ?",
			array( $new_expires, $name, $lease['owner'] )
		);

		return 1 === $this->changes();
	}

	/**
	 * True only when this Connection acquired MySQL's session-scoped GET_LOCK($name) on a specific
	 * writer session and that exact same writer session still holds the named lock.
	 *
	 * @param array{table: string, owner: string, ttl: int, expires: int, lost: bool, mysql_lock: bool, mysql_handle: ?\mysqli, mysql_conn_id: int} $lease
	 */
	private function holds_mysql_named_lock( string $name, array $lease ): bool {
		if ( $this->sqlite() || empty( $lease['mysql_lock'] ) || ! ( $lease['mysql_handle'] instanceof \mysqli ) || $lease['mysql_conn_id'] <= 0 ) {
			return false;
		}
		$writer = $this->resolve_mysqli( 'SELECT IS_USED_LOCK(?)', true );
		if ( $writer !== $lease['mysql_handle'] ) {
			return false;
		}
		try {
			$rows = $this->run( 'SELECT (IS_USED_LOCK(?) = CONNECTION_ID()) AS held, CONNECTION_ID() AS cid', array( $name ) );
		} catch ( DbError ) {
			return false;
		}
		$row = $rows[0] ?? null;

		return is_array( $row )
			&& 1 === (int) ( $row['held'] ?? 0 )
			&& (int) ( $row['cid'] ?? 0 ) === $lease['mysql_conn_id'];
	}

	private function ensure_locks_table( string $table ): void {
		$handle = $this->wpdb->dbh;
		$key    = ( is_object( $handle ) ? spl_object_id( $handle ) : 0 ) . ':' . $table;
		if ( isset( $this->locksReady[ $key ] ) || $this->inTransaction() ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
			return;
		}
		try {
			$this->run(
				"CREATE TABLE IF NOT EXISTS `$table` (`name` VARCHAR(191) NOT NULL, `owner` CHAR(32) NOT NULL, `acquired_at` BIGINT UNSIGNED NOT NULL, `expires_at` BIGINT UNSIGNED NOT NULL, PRIMARY KEY (`name`), KEY `expires_at` (`expires_at`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
			);
			$this->locksReady[ $key ] = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name style.
		} catch ( DbError $e ) {
			throw new \RuntimeException( "cannot prepare lock table $table: " . $e->getMessage(), 0, $e );
		}
	}

	/** @param list<string> $statements idempotent DDL outside request transactions */
	public function applySystemStatements( array $statements ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( $this->inTransaction() ) {
			throw new \LogicException( 'System DDL cannot run inside a transaction' );
		}
		foreach ( $statements as $statement ) {
			$sql = str_replace( '{prefix}', $this->prefix(), $statement );
			if ( preg_match( '/^\s*ALTER\s+TABLE\s+`((?:[^`]|``)+)`\s+ADD\s+COLUMN\s+`((?:[^`]|``)+)`/i', $sql, $m ) === 1 ) {
				$table  = str_replace( '``', '`', $m[1] );
				$column = str_replace( '``', '`', $m[2] );
				if ( $this->run_on_primary( 'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', array( $table, $column ), $table ) !== array() ) {
					continue;
				}
			}
			$this->run( $sql );
		}
	}

	public function insertId(): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		$dbh = $this->wpdb->dbh;
		if ( $dbh instanceof \PDO ) {
			return (int) $dbh->lastInsertId();
		}
		$mysqli = $this->handle instanceof \mysqli ? $this->handle : ( $this->lastMysqli ?? $this->resolve_mysqli( 'UPDATE', true ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.

		return (int) $mysqli->insert_id;
	}

	// ================================================================ transactions

	/**
	 * Open a transaction or create a SQL SAVEPOINT inside an open one. Any throwable rolls back the
	 * transaction (or savepoint) and cleans caches touched within that scope without poisoning an
	 * enclosing transaction that catches the failure.
	 */
	public function transaction( callable $fn ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		if ( $this->depth > 0 ) {
			$this->assert_tx_not_aborted();
			if ( $this->deferred ) {
				return $this->nested_deferred( $fn );
			}
			$this->assert_transaction_handle();
			$savepoint      = 'sp_tx_' . ( ++$this->savepointSeq ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			$this->frames[] = self::empty_frame();
			++$this->depth;
			try {
				$this->tx_query( 'SAVEPOINT ' . $savepoint );
			} catch ( \Throwable $e ) {
				array_pop( $this->frames );
				--$this->depth;
				$this->mark_tx_aborted();
				throw $e;
			}
			try {
				$result = $fn();
				$this->tx_query( 'RELEASE SAVEPOINT ' . $savepoint );
			} catch ( \Throwable $e ) {
				$frame = array_pop( $this->frames ) ?? self::empty_frame();
				--$this->depth;
				try {
					$this->tx_query( 'ROLLBACK TO SAVEPOINT ' . $savepoint );
					$this->tx_query( 'RELEASE SAVEPOINT ' . $savepoint );
				} catch ( \Throwable ) {
					$this->mark_tx_aborted();
				}
				$this->clean_caches( $frame );
				foreach ( $frame['onRollback'] as $cb ) {
					$cb();
				}
				throw $e;
			}
			$frame = array_pop( $this->frames ) ?? self::empty_frame();
			--$this->depth;
			$this->merge_into_top_frame( $frame );

			return $result;
		}
		$this->begin();
		try {
			$result = $fn();
		} catch ( \Throwable $e ) {
			$this->rollback();
			throw $e;
		}
		$this->commit();

		return $result;
	}

	/**
	 * {@see transaction()} for work that usually only reads (a GET handler): the same nesting,
	 * rollback and afterCommit behaviour, but the server's transaction starts at the first statement
	 * that is not a plain SELECT, on this connection or on `$wpdb` (core's and other plugins'
	 * writes). Reads before that point are not in it, so they see committed data, can use read
	 * replicas on HyperDB/Pressable, and hold no locks; a locking read (`FOR UPDATE`) starts it like
	 * a write. Joins an open transaction as it is.
	 */
	public function reading( callable $fn ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		if ( $this->depth > 0 ) {
			return $this->deferred ? $this->nested_deferred( $fn ) : $this->transaction( $fn );
		}
		$this->frames   = array( self::empty_frame() );
		$this->depth    = 1;
		$this->deferred = true;
		$this->watch_cache_writes();
		$this->watch_statements();
		try {
			$result = $fn();
		} catch ( \Throwable $e ) {
			$this->rollback();
			throw $e;
		}
		$this->commit();

		return $result;
	}

	/**
	 * Run $fn inside one consistent database read snapshot (START TRANSACTION ... COMMIT on InnoDB),
	 * even when called inside an outer deferred {@see reading()} scope, so multi-statement reads
	 * (such as row content paired with `_rev` tokens) always observe the exact same commit.
	 */
	public function snapshot( callable $fn ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		if ( $this->depth > 0 ) {
			$this->assert_tx_not_aborted();
			if ( $this->deferred ) {
				$this->start();
			}

			return $fn();
		}

		return $this->transaction( $fn );
	}

	/**
	 * Isolate post-commit `afterCommit` callback failures during $fn: if a write inside $fn commits
	 * and one of its `afterCommit` callbacks throws, pass the throwable to $on_error instead of
	 * aborting $fn after the database commit already succeeded.
	 *
	 * @param callable(\Throwable): void $on_error
	 */
	public function isolatingAfterCommit( callable $on_error, callable $fn ): mixed { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP method name. Preserve the existing PHP parameter name.
		$previous               = $this->afterCommitError; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->afterCommitError = $on_error( ... ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		try {
			return $fn();
		} finally {
			$this->afterCommitError = $previous; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
	}

	/**
	 * Nested call inside a still-deferred reading() transaction: stays unsent while it only reads.
	 * Because no enclosing frame has executed a write yet, rolling back the server transaction if
	 * this frame writes and fails undoes only this frame without poisoning the outer reading().
	 */
	private function nested_deferred( callable $fn ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		$this->frames[] = self::empty_frame();
		++$this->depth;
		try {
			$result = $fn();
		} catch ( \Throwable $e ) {
			$frame = array_pop( $this->frames ) ?? self::empty_frame();
			--$this->depth;
			if ( ! $this->deferred ) {
				try {
					$this->tx_query( 'ROLLBACK' );
					$this->deferred = true;
					$this->handle   = null;
					$this->txHint   = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
					// The next write starts a new server transaction: it is checked again.
					$this->pendingStorageCheck = $this->sqlite() ? null : $this->checkWriteStorage; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
				} catch ( \Throwable ) {
					$this->mark_tx_aborted();
				}
			}
			$this->clean_caches( $frame );
			foreach ( $frame['onRollback'] as $cb ) {
				$cb();
			}
			throw $e;
		}
		$frame = array_pop( $this->frames ) ?? self::empty_frame();
		--$this->depth;
		$this->merge_into_top_frame( $frame );

		return $result;
	}

	private function watch_statements(): void {
		$this->pendingStorageCheck = $this->sqlite() ? null : $this->checkWriteStorage; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		if ( null === $this->watch && function_exists( 'add_filter' ) ) {
			add_filter(
				'query',
				$this->watch = function ( mixed $sql ): mixed {
					if ( is_string( $sql ) && trim( $sql ) !== '' ) {
						$this->before_statement( $sql, true );
					}

					return $sql;
				},
				PHP_INT_MAX
			);
		}
	}

	/** Guard aborted transactions, verify storage before first write, materialize deferred tx, and check HyperDB dataset routing. */
	private function before_statement( string $sql, bool $from_wpdb = false ): void {
		if ( $this->inTxControl ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			return;
		}
		$this->assert_tx_not_aborted();
		if ( self::plain_read( $sql ) ) {
			return;
		}
		// The server transaction starts first, so the storage check runs on the handle (on HyperDB,
		// the writer of the statement's dataset) that the transaction and its writes use.
		if ( $this->deferred ) {
			$this->start( $sql );
			$this->check_storage();
			return;
		}
		$this->check_storage();
		if ( $from_wpdb && $this->depth > 0 && $this->is_hyperdb() ) {
			$this->assert_transaction_handle();
			$target = $this->resolve_mysqli( $sql, true );
			if ( $target !== $this->handle ) {
				throw new DbError( 'cross-dataset write cannot run inside an active transaction on another HyperDB handle', 0 );
			}
			$this->wpdb->dbh = $this->handle;
		}
	}

	/**
	 * Run plain reads on the handle the open transaction writes with, not where HyperDB would route
	 * them: a statement with no dataset table (`information_schema`) would otherwise go to the global
	 * replica, and answer for a server the transaction doesn't write to. Outside a transaction, or
	 * on stock wpdb, $fn runs as it would anyway.
	 */
	public function onTransactionHandle( callable $fn ): mixed { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP method name. Preserve the existing PHP parameter name.
		$previous         = $this->pinnedRead; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->pinnedRead = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		try {
			return $fn();
		} finally {
			$this->pinnedRead = $previous; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
	}

	/** The app's storage check, once per server transaction: armed when one starts, cleared once it passes. */
	private function check_storage(): void {
		if ( null === $this->pendingStorageCheck ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			return;
		}
		$check                     = $this->pendingStorageCheck; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->pendingStorageCheck = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		try {
			$check();
		} catch ( \Throwable $e ) {
			$this->pendingStorageCheck = $check; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			throw $e;
		}
	}

	private function stop_watching_statements(): void {
		if ( null !== $this->watch && function_exists( 'remove_filter' ) ) {
			remove_filter( 'query', $this->watch, PHP_INT_MAX );
			$this->watch = null;
		}
		$this->pendingStorageCheck = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
	}

	/** A SELECT that takes no lock and writes nothing; anything else belongs inside the transaction. */
	private static function plain_read( string $sql ): bool {
		return preg_match( '/^\s*SELECT\b/i', $sql ) === 1 && preg_match( '/\bFOR\s+(UPDATE|SHARE)\b|\bLOCK\s+IN\s+SHARE\s+MODE\b|\bINTO\s+(OUTFILE|DUMPFILE|@)|:=|\b(GET_LOCK|RELEASE_LOCK|IS_USED_LOCK|IS_FREE_LOCK|CONNECTION_ID|NEXTVAL|SETVAL|LAST_INSERT_ID|ROW_COUNT)\s*\(/i', $sql ) !== 1;
	}

	/**
	 * Tell the server about the deferred transaction. On the handle itself: this can run inside
	 * `$wpdb->query()` (its `query` filter), where a second `$wpdb->query()` would change what wpdb
	 * remembers about the statement it is about to run.
	 */
	private function start( string $sql = '' ): void {
		$this->pin_primary();
		$hint              = $this->is_hyperdb() ? $this->write_hint( $sql ) : '';
		$dbh               = $this->sqlite() ? $this->wpdb->dbh : $this->resolve_mysqli( $hint, true );
		$prev              = $this->inTxControl; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->inTxControl = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		try {
			$started = $dbh instanceof \PDO ? $dbh->query( 'START TRANSACTION' ) : $dbh->query( 'START TRANSACTION' );
		} catch ( \Throwable $e ) {
			throw new DbError( 'START TRANSACTION failed: ' . $e->getMessage(), 0 );
		} finally {
			$this->inTxControl = $prev; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
		if ( false === $started ) {
			throw new DbError( 'START TRANSACTION failed: ' . ( $dbh instanceof \mysqli ? $dbh->error : '' ), $dbh instanceof \mysqli ? $dbh->errno : 0 );
		}
		++$this->wpdb->num_queries; // counted where `$wpdb->query()` would have counted it
		if ( $this->is_hyperdb() && $dbh instanceof \mysqli ) {
			$this->wpdb->dbh = $dbh;
			$this->txHint    = $hint; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
		$this->deferred = false;
		$this->handle   = $dbh;
	}

	/**
	 * Open the outermost transaction by hand, for a save that WordPress drives through hooks (§4.9):
	 * SpacePress's own transactions join it until commit() or rollback() ends it. Throws if one is open.
	 */
	public function begin(): void {
		if ( $this->depth > 0 ) {
			throw new \LogicException( 'A transaction is already open' );
		}
		$this->pin_primary();
		if ( $this->is_hyperdb() ) {
			$hint         = $this->write_hint();
			$this->txHint = $hint; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			$this->handle = $this->resolve_mysqli( $hint, true );
			try {
				$this->tx_query( 'START TRANSACTION' );
			} catch ( \Throwable $e ) {
				$this->handle = null;
				$this->txHint = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
				throw $e;
			}
			$this->wpdb->dbh = $this->handle;
		} else {
			$this->tx_query( 'START TRANSACTION' );
			$this->handle = $this->sqlite() ? $this->wpdb->dbh : $this->resolve_mysqli( 'START TRANSACTION', true );
		}
		$this->frames = array( self::empty_frame() );
		$this->depth  = 1;
		$this->watch_cache_writes();
		$this->watch_statements();
	}

	/** Commit the outermost transaction, then run its afterCommit callbacks. A failed COMMIT rolls back. */
	public function commit(): void {
		if ( $this->rollbackOnly ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			$this->rollback();
			throw new \RuntimeException( 'Cannot commit: a joined transaction failed' );
		}
		try {
			// The transaction's own last statements (beforeCommit): they commit or roll back with it.
			while ( isset( $this->frames[0] ) && array() !== $this->frames[0]['beforeCommit'] ) {
				array_shift( $this->frames[0]['beforeCommit'] )();
			}
			if ( $this->rollbackOnly ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
				throw new \RuntimeException( 'Cannot commit: a joined transaction failed' );
			}
			$this->stop_watching_statements();
			// A deferred transaction that only read never reached the server: there is nothing to commit.
			if ( ! $this->deferred ) {
				// wpdb reconnects and retries a query after a lost connection: the server rolled the transaction
				// back, and what ran after it (Action Scheduler's writes) committed on its own. Don't commit the rest.
				if ( $this->active_primary_handle() !== $this->handle ) {
					throw new \RuntimeException( 'Cannot commit: the database connection was lost and replaced during the transaction' );
				}
				$this->tx_query( 'COMMIT' );
				// wpdb may have reconnected for the COMMIT itself: the server rolled the transaction back and
				// the new connection committed nothing. Report it as the failure it is.
				if ( $this->active_primary_handle() !== $this->handle ) {
					throw new \RuntimeException( 'Commit failed: the database connection was lost and replaced while committing' );
				}
			}
		} catch ( \Throwable $e ) {
			$this->rollback();
			throw $e;
		}
		$top           = $this->frames[0] ?? self::empty_frame();
		$this->depth   = 0;
		$after         = $top['afterCommit'];
		$wrote_post    = $top['wrotePost'];
		$wrote_term    = $top['wroteTerm'];
		$wrote_comment = $top['wroteComment'];
		$this->reset();
		// First, and not as an afterCommit callback: one of those throwing must not skip it.
		if ( $wrote_post && function_exists( 'wp_cache_set_posts_last_changed' ) ) {
			wp_cache_set_posts_last_changed();
		}
		if ( $wrote_term && function_exists( 'wp_cache_set_terms_last_changed' ) ) {
			wp_cache_set_terms_last_changed();
		}
		if ( $wrote_comment && function_exists( 'wp_cache_set_comments_last_changed' ) ) {
			wp_cache_set_comments_last_changed();
		}
		foreach ( $after as $cb ) {
			$this->run_after_commit( $cb );
		}
	}

	/** Roll the outermost transaction back, clean the caches it touched, run its onRollback callbacks. */
	public function rollback(): void {
		$this->stop_watching_statements();
		$this->depth = 0;
		$combined    = self::empty_frame();
		foreach ( $this->frames as $frame ) {
			$combined = self::merge_frames( $combined, $frame );
		}
		$undo = $combined['onRollback'];
		try {
			if ( ! $this->deferred ) {
				$this->tx_query( 'ROLLBACK' );
			}
		} finally {
			$this->clean_caches( $combined );
			$this->reset();
		}
		foreach ( $undo as $cb ) {
			$cb();
		}
	}

	public function inTransaction(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		return $this->depth > 0;
	}

	/** Mark the active transaction rollback-only so an enclosing caller cannot commit after a nested refusal. */
	public function markRollbackOnly(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( $this->depth > 0 ) {
			$this->rollbackOnly = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
	}

	public function isRollbackOnly(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		return $this->depth > 0 && $this->rollbackOnly; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
	}

	/**
	 * Run $cb as the open transaction's last statements, just before COMMIT, so what it writes is
	 * held for the shortest time and commits or rolls back with everything else. A throw rolls the
	 * transaction back. Without a transaction it runs now.
	 */
	public function beforeCommit( callable $cb ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( $this->depth > 0 && array() !== $this->frames ) {
			$this->frames[ count( $this->frames ) - 1 ]['beforeCommit'][] = $cb;
		} else {
			$cb();
		}
	}

	public function afterCommit( callable $cb ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( $this->depth > 0 && array() !== $this->frames ) {
			$this->frames[ count( $this->frames ) - 1 ]['afterCommit'][] = $cb;
		} else {
			$this->run_after_commit( $cb );
		}
	}

	private function run_after_commit( callable $cb ): void {
		if ( null === $this->afterCommitError ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			$cb();

			return;
		}
		try {
			$cb();
		} catch ( \Throwable $e ) {
			( $this->afterCommitError )( $e ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
	}

	public function onRollback( callable $cb ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( $this->depth > 0 && array() !== $this->frames ) {
			$this->frames[ count( $this->frames ) - 1 ]['onRollback'][] = $cb;
		}
	}

	public function touchPost( int $id ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( $this->depth > 0 && $id > 0 && ! $this->cleaningCaches && array() !== $this->frames ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			$this->frames[ count( $this->frames ) - 1 ]['touchedPosts'][ $id ] = true;
		}
	}

	public function touchOption( string $name ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( $this->depth > 0 && '' !== $name && ! $this->cleaningCaches && array() !== $this->frames ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			$this->frames[ count( $this->frames ) - 1 ]['touchedOptions'][ $name ] = true;
		}
	}

	public function touchTerm( int $id, string $taxonomy = '' ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( $this->depth > 0 && $id > 0 && ! $this->cleaningCaches && array() !== $this->frames ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			$idx = count( $this->frames ) - 1;
			$this->frames[ $idx ]['touchedTerms'][ $id ] ??= array();
			if ( '' !== $taxonomy ) {
				$this->frames[ $idx ]['touchedTerms'][ $id ][ $taxonomy ] = true;
			}
			$this->frames[ $idx ]['wroteTerm'] = true;
		}
	}

	public function touchObjectTerms( int $objectId, string $taxonomy = '', string $objectType = '' ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP method name. Preserve the existing PHP variable name.
		if ( $this->depth > 0 && $objectId > 0 && ! $this->cleaningCaches && array() !== $this->frames ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP property name. Preserve the existing PHP variable name.
			$idx = count( $this->frames ) - 1;
			$this->frames[ $idx ]['touchedObjects'][ $objectId ] ??= array( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				'types'      => array(),
				'taxonomies' => array(),
			);
			if ( '' !== $objectType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				$this->frames[ $idx ]['touchedObjects'][ $objectId ]['types'][ $objectType ] = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			}
			if ( '' !== $taxonomy ) {
				$this->frames[ $idx ]['touchedObjects'][ $objectId ]['taxonomies'][ $taxonomy ] = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			}
			$this->frames[ $idx ]['wroteTerm'] = true;
		}
	}

	public function touchComment( int $id ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( $this->depth > 0 && $id > 0 && ! $this->cleaningCaches && array() !== $this->frames ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			$idx = count( $this->frames ) - 1;
			$this->frames[ $idx ]['touchedComments'][ $id ] = true;
			$this->frames[ $idx ]['wroteComment']           = true;
		}
	}

	/**
	 * A post was written inside the open transaction, by the stores or by core (`clean_post_cache`).
	 * WordPress moved its `posts` change stamp then, before the write was committed, so another
	 * request may have cached something it read from before the write under the new stamp:
	 * commit() moves the stamp once more as soon as the write is visible.
	 */
	public function wrotePost(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( $this->depth > 0 && ! $this->cleaningCaches && array() !== $this->frames ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			$this->frames[ count( $this->frames ) - 1 ]['wrotePost'] = true;
		}
	}

	/**
	 * Calls wrotePost() and cache-touch tracking hooks on WordPress core cache mutations, registered
	 * once per connection: stores are built per editor save (Plugin::fillEditorDefaults), and each
	 * must not add another listener.
	 */
	public function watchPostWrites(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		$this->watch_cache_writes();
	}

	private function watch_cache_writes(): void {
		if ( $this->watchingCaches || ! function_exists( 'add_action' ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
			return;
		}
		$this->watchingCaches = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		add_action(
			'clean_post_cache',
			function ( mixed $post_id = 0 ): void {
				$this->wrotePost();
				if ( is_numeric( $post_id ) && (int) $post_id > 0 ) {
					$this->touchPost( (int) $post_id );
				}
			}
		);
		foreach ( array( 'created_term', 'edited_term', 'delete_term' ) as $hook ) {
			add_action(
				$hook,
				function ( mixed $term_id, mixed $tt_id = 0, mixed $taxonomy = '' ): void {
					$this->touchTerm( (int) $term_id, is_string( $taxonomy ) ? $taxonomy : '' );
				},
				10,
				3
			);
		}
		add_action(
			'clean_term_cache',
			function ( mixed $ids, mixed $taxonomy = '' ): void {
				$tax = is_string( $taxonomy ) ? $taxonomy : '';
				foreach ( (array) $ids as $id ) {
					$this->touchTerm( (int) $id, $tax );
				}
			},
			10,
			2
		);
		foreach ( array( 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $hook ) {
			add_action(
				$hook,
				function ( mixed $meta_id, mixed $object_id ): void {
					$this->touchTerm( (int) $object_id );
				},
				10,
				2
			);
		}
		add_action(
			'set_object_terms',
			function ( mixed $object_id, mixed $terms = array(), mixed $tt_ids = array(), mixed $taxonomy = '' ): void {
				$oid  = (int) $object_id;
				$tax  = is_string( $taxonomy ) ? $taxonomy : '';
				$type = $oid > 0 && function_exists( 'get_post_type' ) ? (string) get_post_type( $oid ) : '';
				$this->touchObjectTerms( $oid, $tax, $type );
				foreach ( (array) $terms as $t ) {
					if ( is_numeric( $t ) && (int) $t > 0 ) {
						$this->touchTerm( (int) $t, $tax );
					}
				}
			},
			10,
			4
		);
		add_action(
			'deleted_term_relationships',
			function ( mixed $object_id, mixed $tt_ids = array(), mixed $taxonomy = '' ): void {
				$oid  = (int) $object_id;
				$tax  = is_string( $taxonomy ) ? $taxonomy : '';
				$type = $oid > 0 && function_exists( 'get_post_type' ) ? (string) get_post_type( $oid ) : '';
				$this->touchObjectTerms( $oid, $tax, $type );
			},
			10,
			3
		);
		add_action(
			'clean_object_term_cache',
			function ( mixed $object_ids, mixed $object_type = '' ): void {
				$type = is_string( $object_type ) ? $object_type : '';
				foreach ( (array) $object_ids as $oid ) {
					$this->touchObjectTerms( (int) $oid, '', $type );
				}
			},
			10,
			2
		);
		foreach ( array( 'wp_insert_comment', 'edit_comment', 'delete_comment', 'clean_comment_cache' ) as $hook ) {
			add_action(
				$hook,
				function ( mixed $id ): void {
					$this->touchComment( (int) $id );
				}
			);
		}
		add_action(
			'transition_comment_status',
			function ( mixed $new, mixed $old, mixed $comment ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- Preserve the existing PHP parameter name.
				if ( $comment instanceof \WP_Comment ) {
					$this->touchComment( (int) $comment->comment_ID );
				}
			},
			10,
			3
		);
		foreach ( array( 'added_comment_meta', 'updated_comment_meta', 'deleted_comment_meta' ) as $hook ) {
			add_action(
				$hook,
				function ( mixed $meta_id, mixed $object_id ): void {
					$this->touchComment( (int) $object_id );
				},
				10,
				2
			);
		}
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action(
				$hook,
				function ( mixed $meta_id, mixed $object_id ): void {
					$this->wrotePost();
					$this->touchPost( (int) $object_id );
				},
				10,
				2
			);
		}
	}

	/** Run a core write (wp_insert_post, update_field, ...) with the editor hooks muted. */
	public function core( callable $fn ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		++$this->busy;
		try {
			return $fn();
		} finally {
			--$this->busy;
		}
	}

	public function busy(): bool {
		return $this->busy > 0;
	}

	private function query( string $sql ): void {
		if ( $this->wpdb->query( $sql ) === false ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Preserve the transaction adapter’s complete SQL statement.
			throw new DbError( "$sql failed: " . $this->wpdb->last_error, 0 );
		}
	}

	/**
	 * Execute a transaction control statement (SAVEPOINT / RELEASE / ROLLBACK TO / COMMIT / ROLLBACK)
	 * on the exact pinned primary handle on HyperDB, or through `$wpdb->query()` otherwise.
	 */
	private function tx_query( string $sql ): void {
		$prev              = $this->inTxControl; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->inTxControl = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		try {
			if ( $this->is_hyperdb() && $this->handle instanceof \mysqli ) {
				if ( $this->handle->query( $sql ) === false ) {
					throw new DbError( "$sql failed: " . $this->handle->error, $this->handle->errno );
				}
				++$this->wpdb->num_queries;

				return;
			}
			$this->query( $sql );
		} finally {
			$this->inTxControl = $prev; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
	}

	/** Clean all WordPress cache groups touched within $frame (posts, options, terms, term_meta, object_terms, comments, SCF). */
	private function clean_caches( array $frame ): void {
		$previous             = $this->cleaningCaches; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->cleaningCaches = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		try {
			foreach ( array_keys( $frame['touchedPosts'] ) as $id ) {
				if ( function_exists( 'clean_post_cache' ) ) {
					clean_post_cache( $id );
				}
			}
			foreach ( array_keys( $frame['touchedOptions'] ) as $name ) {
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $name, 'options' );
				}
			}
			if ( array() !== $frame['touchedOptions'] && function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
			}
			$terms_by_tax = array();
			foreach ( $frame['touchedTerms'] as $term_id => $taxonomies ) {
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $term_id, 'terms' );
					wp_cache_delete( $term_id, 'term_meta' );
				}
				foreach ( array_keys( $taxonomies ) as $tax ) {
					$terms_by_tax[ $tax ][] = $term_id;
				}
			}
			foreach ( $terms_by_tax as $tax => $ids ) {
				if ( function_exists( 'clean_term_cache' ) ) {
					clean_term_cache( $ids, (string) $tax, true );
				}
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $tax . '_children', 'options' );
				}
			}
			foreach ( $frame['touchedObjects'] as $object_id => $entry ) {
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $object_id, 'object_terms' );
					foreach ( array_keys( $entry['taxonomies'] ) as $tax ) {
						wp_cache_delete( $object_id, $tax . '_relationships' );
					}
				}
				$types = array_keys( $entry['types'] );
				if ( array() === $types && function_exists( 'get_post_type' ) ) {
					$detected = get_post_type( $object_id );
					if ( is_string( $detected ) && '' !== $detected ) {
						$types[] = $detected;
					}
				}
				foreach ( $types as $type ) {
					if ( function_exists( 'clean_object_term_cache' ) ) {
						clean_object_term_cache( $object_id, (string) $type );
					}
				}
			}
			if ( ( array() !== $frame['touchedTerms'] || array() !== $frame['touchedObjects'] ) && function_exists( 'wp_cache_set_terms_last_changed' ) ) {
				wp_cache_set_terms_last_changed();
			}
			foreach ( array_keys( $frame['touchedComments'] ) as $comment_id ) {
				if ( function_exists( 'clean_comment_cache' ) ) {
					clean_comment_cache( $comment_id );
				}
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $comment_id, 'comment' );
					wp_cache_delete( $comment_id, 'comments' );
					wp_cache_delete( $comment_id, 'comment_meta' );
				}
			}
			if ( array() !== $frame['touchedComments'] && function_exists( 'wp_cache_set_comments_last_changed' ) ) {
				wp_cache_set_comments_last_changed();
			}
			if ( function_exists( 'acf_get_store' ) ) {
				acf_get_store( 'values' )->reset();
			}
		} finally {
			$this->cleaningCaches = $previous; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		}
	}

	/** @return array{beforeCommit: list<callable>, afterCommit: list<callable>, onRollback: list<callable>, touchedPosts: array<int, true>, touchedOptions: array<string, true>, touchedTerms: array<int, array<string, true>>, touchedObjects: array<int, array{types: array<string, true>, taxonomies: array<string, true>}>, touchedComments: array<int, true>, wrotePost: bool, wroteTerm: bool, wroteComment: bool} */
	private static function empty_frame(): array {
		return array(
			'beforeCommit'    => array(),
			'afterCommit'     => array(),
			'onRollback'      => array(),
			'touchedPosts'    => array(),
			'touchedOptions'  => array(),
			'touchedTerms'    => array(),
			'touchedObjects'  => array(),
			'touchedComments' => array(),
			'wrotePost'       => false,
			'wroteTerm'       => false,
			'wroteComment'    => false,
		);
	}

	private function merge_into_top_frame( array $child ): void {
		$idx                  = count( $this->frames ) - 1;
		$this->frames[ $idx ] = self::merge_frames( $this->frames[ $idx ], $child );
	}

	private static function merge_frames( array $parent, array $child ): array { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- Preserve the existing PHP parameter name.
		array_push( $parent['beforeCommit'], ...$child['beforeCommit'] );
		array_push( $parent['afterCommit'], ...$child['afterCommit'] );
		array_push( $parent['onRollback'], ...$child['onRollback'] );
		$parent['touchedPosts']    += $child['touchedPosts'];
		$parent['touchedOptions']  += $child['touchedOptions'];
		$parent['touchedComments'] += $child['touchedComments'];
		foreach ( $child['touchedTerms'] as $tid => $taxes ) {
			$parent['touchedTerms'][ $tid ] = ( $parent['touchedTerms'][ $tid ] ?? array() ) + $taxes;
		}
		foreach ( $child['touchedObjects'] as $oid => $entry ) {
			$existing                         = $parent['touchedObjects'][ $oid ] ?? array(
				'types'      => array(),
				'taxonomies' => array(),
			);
			$parent['touchedObjects'][ $oid ] = array(
				'types'      => $existing['types'] + $entry['types'],
				'taxonomies' => $existing['taxonomies'] + $entry['taxonomies'],
			);
		}
		$parent['wrotePost']    = $parent['wrotePost'] || $child['wrotePost'];
		$parent['wroteTerm']    = $parent['wroteTerm'] || $child['wroteTerm'];
		$parent['wroteComment'] = $parent['wroteComment'] || $child['wroteComment'];

		return $parent;
	}

	private function reset(): void {
		$this->rollbackOnly = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->txAborted    = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->deferred     = false;
		$this->handle       = null;
		$this->txHint       = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
		$this->frames       = array();
	}
}
