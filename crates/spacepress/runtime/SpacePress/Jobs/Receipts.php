<?php

declare(strict_types=1);

namespace SpacePress\Jobs;

use SpacePress\HttpError;
use SpacePress\Js;
use SpacePress\Response;
use SpacePress\Viewer;

use function SpacePress\db;

/**
 * At-most-once results (§6.1): `once(key, fn)` in compiled code and the `Idempotency-Key` header on
 * creates and `idempotent: true` actions. A receipt is written in the caller's transaction, so a
 * rollback forgets it and the next attempt runs again.
 */
final class Receipts {

	public const MAX_KEY = 64;

	/** Fingerprint of the operation input that once() calls are made for (§6.1: same key + different input → 409). */
	private static string $fingerprint = '';

	/** Active once() scope ID for nested-vs-sibling tracking (0 = top-level). */
	private static int $scope_id = 0;

	/** Monotonic scope ID allocator. */
	private static int $next_scope_id = 0;

	/**
	 * Pending sibling tail promise per parent scope ID, so concurrent sibling once() calls
	 * never interleave SQL savepoints on the single database connection.
	 *
	 * @var array<int, \SpacePress\JsPromise>
	 */
	private static array $active_child = array();

	public static function scope(): int {
		return self::$scope_id;
	}

	/** Run $fn with the active once() scope ID set to $scope_id. */
	public static function inScope( int $scope_id, callable $fn ): mixed { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Match runtime helper conventions.
		$previous       = self::$scope_id;
		self::$scope_id = $scope_id;
		try {
			return $fn();
		} finally {
			self::$scope_id = $previous;
		}
	}

	/** Run $fn under a fresh once() scope ID (used by nested synchronous JsJobs::run roots). */
	public static function inFreshScope( callable $fn ): mixed { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Match runtime helper conventions.
		return self::inScope( ++self::$next_scope_id, $fn );
	}

	/** Clear in-flight async once() tracking when an outermost JsJobs::run() finishes. */
	public static function reset(): void {
		self::$scope_id     = 0;
		self::$active_child = array();
	}

	/**
	 * once() is bound to the input of the operation it runs in: an action or create body
	 * (aroundOperation) or a job's input (Runner). Other contexts (update/delete hooks, wp-admin saves,
	 * CLI) bind to the key alone, so their keys must name what they guard (e.g. include the row id).
	 */
	/** Run $fn with once() bound to this input: the action/create body, or the job's input. */
	public static function withFingerprint( string $hash, callable $fn ): mixed { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP method name. Preserve the existing PHP parameter name.
		$previous          = self::$fingerprint;
		self::$fingerprint = $hash;
		try {
			return $fn();
		} finally {
			self::$fingerprint = $previous;
		}
	}

	/** `once(key, fn)`: scope 'fn', keyed per calling user, bound to the current operation's input. */
	public static function once( string $scope, mixed $key, \Closure $fn ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve the existing PHP parameter name.
		if ( ! is_string( $key ) ) {
			throw new \SpacePress\JsError( 'once key must be a string', 'TypeError' );
		}
		$valid_key                 = self::key( $key, '' );
		$user_id                   = (int) ( db()->actor()['id'] ?? 0 );
		$hash                      = self::$fingerprint ?: hash( 'sha256', '' ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep the existing falsey fallback.
		$where                     = 'WHERE "scope" = ? AND "key" = ? AND "userId" = ?';
		[$scope_bytes, $key_bytes] = array( Storage::bytes( $scope ), Storage::bytes( $valid_key ) );
		$parent_scope              = self::$scope_id;
		$prev                      = self::$active_child[ $parent_scope ] ?? null;
		$my_scope                  = ++self::$next_scope_id;
		$sync_done                 = false;
		$sync_value                = null;
		$promise                   = null;

		$promise = \SpacePress\JsJobs::async(
			static function () use ( $scope_bytes, $key_bytes, $user_id, $hash, $where, $fn, $parent_scope, $my_scope, $prev, &$sync_done, &$sync_value, &$promise ): mixed {
				try {
					if ( null !== $prev ) {
						$gate = new \SpacePress\JsPromise();
						$prev->observe( static fn () => $gate->resolve( null ) );
						\SpacePress\JsJobs::await( $gate );
					}
					$stored = db()->transaction(
						static function () use ( $scope_bytes, $key_bytes, $user_id, $hash, $where, $fn, $my_scope ): array {
							$replayed = false;
							$existing = self::claim( $scope_bytes, $key_bytes, $user_id, $hash, $where, $replayed );
							if ( null !== $existing ) {
								return $existing;
							}
							$value = self::inScope( $my_scope, $fn );
							if ( $value instanceof \SpacePress\JsPromise ) {
								$value = \SpacePress\JsJobs::await( $value );
							}
							$result = array( 'data' => $value );
							Storage::run( "UPDATE {receipts} SET \"state\" = 'done', \"result\" = ? $where", array( serialize( Js::clone( $result ) ), $scope_bytes, $key_bytes, $user_id ) );
							return $result;
						}
					);
				} finally {
					if ( null !== $promise && ( self::$active_child[ $parent_scope ] ?? null ) === $promise ) {
						unset( self::$active_child[ $parent_scope ] );
					}
				}
				$sync_value = $stored['data'] ?? null;
				$sync_done  = true;
				return $sync_value;
			}
		);

		if ( $sync_done ) {
			return $sync_value;
		}
		if ( \SpacePress\JsPromise::REJECTED === $promise->state ) {
			$promise->handled = true;
			\SpacePress\JsJobs::untrackRejection( $promise );
			throw Js::throwable( $promise->result );
		}
		self::$active_child[ $parent_scope ] = $promise;
		return $promise;
	}

	/** Extensions::aroundOperation: creates always, actions when `idempotent: true`. */
	public static function around( string $scope, array $spec, string $rawBody, array $headers, ?Viewer $viewer, callable $next ): Response { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$key  = $headers['idempotency-key'] ?? null;
		$next = static fn (): Response => self::withFingerprint( hash( 'sha256', $rawBody ), $next ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		if ( null === $key || ( str_starts_with( $scope, 'action:' ) && ! ( $spec['idempotent'] ?? false ) ) ) {
			return $next();
		}
		$replayed = false;
		$stored   = self::remember(
			$scope,
			self::key( $key, '/Idempotency-Key' ),
			(int) ( $viewer?->user['id'] ?? 0 ),
			hash( 'sha256', $rawBody ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			static function () use ( $next ): array {
				$response = $next();

				return array(
					'status' => $response->status,
					'data'   => $response->data,
				);
			},
			$replayed,
			static function ( array $result ) use ( $scope ): array {
				if ( str_starts_with( $scope, 'action:' ) ) {
					$result['data'] = Js::jsonTree( $result['data'] );
				}
				return $result;
			}
		);
		$response = Response::json( $stored['data'] ?? null, (int) ( $stored['status'] ?? 200 ) );

		return $replayed ? $response->withHeaders( array( 'Idempotent-Replayed' => 'true' ) ) : $response;
	}

	private static function key( string $key, string $pointer ): string {
		if ( '' === $key || mb_strlen( $key, 'UTF-8' ) > self::MAX_KEY ) {
			throw new HttpError( 400, 'invalid_idempotency_key', 'Idempotency keys are 1 to ' . self::MAX_KEY . ' characters', '' === $pointer ? null : $pointer );
		}

		return $key;
	}

	/**
	 * Claim a receipt key in the current transaction, or return the stored result on replay.
	 *
	 * @return ?array stored result on replay, or null when freshly claimed
	 */
	private static function claim( mixed $scope_bytes, mixed $key_bytes, int $user_id, string $hash, string $where, bool &$replayed ): ?array {
		// Claim first: the primary key decides a race (the loser waits, then is ignored), and no
		// locking read ever runs on an absent key, so two first uses can't deadlock on gap locks.
		Storage::run(
			Storage::insertIgnore() . ' INTO {receipts} ("scope", "key", "userId", "inputHash", "state", "createdAt") VALUES (?, ?, ?, ?, \'started\', ?)',
			array( $scope_bytes, $key_bytes, $user_id, $hash, Js::iso( Js::now() ) )
		);
		$existing = Storage::changes() === 1 ? null
			: Storage::run( "SELECT \"inputHash\", \"state\", \"result\" FROM {receipts} $where" . Storage::forShare(), array( $scope_bytes, $key_bytes, $user_id ) )[0] ?? null;
		if ( null === $existing ) {
			return null;
		}
		if ( ! hash_equals( (string) $existing['inputHash'], $hash ) ) {
			throw new HttpError( 409, 'idempotency_mismatch', 'This idempotency key was used with a different request' );
		}
		if ( 'done' !== $existing['state'] ) {
			throw new HttpError( 409, 'outcome_unknown', 'A request with this idempotency key started but has no recorded outcome' );
		}
		$replayed = true;
		$result   = unserialize(
			(string) $existing['result'],
			array(
				'allowed_classes' => array(
					\stdClass::class,
					\SpacePress\RegExp::class,
					\SpacePress\JsObject::class,
					\SpacePress\JsArray::class,
					\SpacePress\JsError::class,
					\SpacePress\JsSet::class,
					\SpacePress\JsMap::class,
					\SpacePress\JsDate::class,
				),
			)
		);

		return is_array( $result ) ? $result : array();
	}

	/** @param callable(): array $run @return array the stored result */
	private static function remember( string $scope, string $key, int $user_id, string $hash, callable $run, bool &$replayed = false, ?callable $snapshot = null ): array {
		return db()->transaction(
			static function () use ( $scope, $key, $user_id, $hash, $run, &$replayed, $snapshot ): array {
				$where                     = 'WHERE "scope" = ? AND "key" = ? AND "userId" = ?';
				[$scope_bytes, $key_bytes] = array( Storage::bytes( $scope ), Storage::bytes( $key ) );
				$existing                  = self::claim( $scope_bytes, $key_bytes, $user_id, $hash, $where, $replayed );
				if ( null !== $existing ) {
					return $existing;
				}
				$result = $run();
				// serialize() keeps empty objects and lists apart, so a replay is byte-identical.
				Storage::run( "UPDATE {receipts} SET \"state\" = 'done', \"result\" = ? $where", array( serialize( null === $snapshot ? $result : $snapshot( $result ) ), $scope_bytes, $key_bytes, $user_id ) );

				return $result;
			}
		);
	}
}
