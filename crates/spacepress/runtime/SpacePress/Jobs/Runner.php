<?php

declare(strict_types=1);

namespace SpacePress\Jobs;

use SpacePress\Js;
use SpacePress\Wp\Jobs\ActionSchedulerQueue;

use function SpacePress\db;

/**
 * Runs one queued job (§6.1): claim it with a monotonic fencing token (`attempt_token`), call the
 * handler outside an open DB transaction with no user (so slow external calls never hold InnoDB row
 * locks), then record done / failed with backoff / dead only if the attempt token still matches.
 * Action Scheduler never retries, so failures are re-scheduled here and AS only ever sees completed
 * actions.
 */
final class Runner {

	/** Seconds before attempt n+1: 1m, 5m, 15m, 1h, 3h, 6h, 12h, then 24h. */
	public const BACKOFF             = array( 60, 300, 900, 3600, 10800, 21600, 43200, 86400 );
	public const STUCK_MS            = 600_000;
	public const RECEIPT_TTL_MS      = 7 * 86_400_000;
	public const RECEIPT_SWEEP_LIMIT = 1000;
	public const STUCK_REQUEUE_LIMIT = 100;
	public const DEFAULT_RETRIES     = 3;

	/** @return array{id: string, state: string, attempts: int, error?: string}|null null when the job isn't runnable or was fenced */
	public static function run( string $id ): ?array {
		$db     = db();
		$locked = $db->transaction(
			static function () use ( $id ): ?array {
				$row = Storage::run( 'SELECT * FROM {jobs} WHERE "id" = ?' . Storage::forUpdate(), array( $id ) )[0] ?? null;
				if ( null === $row || ! in_array( $row['state'], array( 'pending', 'failed' ), true ) ) {
					return null;
				}
				$token = (int) ( $row['attempt_token'] ?? 0 ) + 1;
				// Running reclaims the key (a failed job released it). If a newer job holds it, the unique
				// index ignores the update and this attempt waits a minute: two jobs never run one key.
				Storage::run(
					Storage::updateIgnore() . ' {jobs} SET "state" = \'running\', "lockedAt" = ?, "dedupe" = "key", "attempt_token" = ? WHERE "id" = ?',
					array( Js::iso( Js::now() ), $token, $id )
				);
				if ( Storage::changes() === 0 ) {
					$later = Js::iso( Js::now() + 60_000 );
					Storage::run( 'UPDATE {jobs} SET "runAt" = ? WHERE "id" = ?', array( $later, $id ) );
					ActionSchedulerQueue::schedule( $id, $later );

					return null;
				}
				$row['attempt_token'] = $token;

				return $row;
			}
		);
		if ( null === $locked ) {
			return null;
		}
		$attempt  = (int) $locked['attempts'] + 1;
		$token    = (int) $locked['attempt_token'];
		$previous = $db->actor();
		$db->setActor( null );
		$committed = false;
		try {
			$spec = Jobs::spec( (string) $locked['job'] );
			// Exact integers (row ids), and `{}` stays an object in json() input fields.
			$input   = Js::decodeJson( (string) $locked['input'], 4096 );
			$input   = \SpacePress\Seam::toPhp( $input, $spec['input'] ?? array() );
			$ctx     = array(
				'user'         => null,
				'attempt'      => $attempt,
				'jobId'        => $id,
				'attemptToken' => $token,
			);
			$updated = Receipts::withFingerprint(
				hash( 'sha256', (string) $locked['input'] ),
				static function () use ( $spec, $input, $ctx, $attempt, $id, $token, $db, &$committed ): int {
					// Run both built-in and user-defined job handlers outside an open DB transaction:
					// slow HTTP fetches (up to 60s) must never hold InnoDB row locks or leak external
					// side effects across a rolled-back transaction. Each DB write / once() / enqueue
					// inside the handler manages its own short transaction. Isolate post-commit callback
					// failures from already-committed handler writes so a throwing afterCommit hook
					// cannot trigger a retry that duplicates committed effects.
					$run_handler = static function () use ( $spec, $input, $ctx ): void {
						if ( ! is_string( $spec['handler'] ) ) {
							( $spec['handler'] )( is_array( $input ) ? $input : array(), $ctx );
						} else {
							$fn       = '\\SpacePressApp\\' . $spec['handler'];
							$js_input = \SpacePress\Seam::toJs( is_array( $input ) ? $input : array(), $spec['input'] ?? array() );
							$js_ctx   = \SpacePress\Seam::ctx( $ctx );
							\SpacePress\Fetch::inJob( static fn (): mixed => \SpacePress\Timers::run( static fn (): mixed => $fn( $js_ctx, $js_input ) ) );
						}
					};
					$store       = $db->store();
					if ( $store instanceof \SpacePress\Wp\CompositeStore ) {
						$store->db->isolatingAfterCommit(
							static function ( \Throwable $e ) use ( $id ): void {
								error_log( '[spacepress] job ' . $id . ': a commit callback failed: ' . $e->getMessage() );
							},
							$run_handler
						);
					} else {
						$run_handler();
					}

					return $db->transaction(
						static function () use ( $attempt, $id, $token, &$committed ): int {
							// First commit callback: anything after it (other features' callbacks) runs on committed state.
							\SpacePress\Extensions::afterCommit(
								static function () use ( &$committed ): void {
									$committed = true;
								}
							);
							Storage::run(
								'UPDATE {jobs} SET "state" = \'done\', "attempts" = ?, "dedupe" = NULL, "lockedAt" = NULL, "lastError" = NULL, "doneAt" = ? WHERE "id" = ? AND "state" = \'running\' AND "attempt_token" = ?',
								array( $attempt, Js::iso( Js::now() ), $id, $token )
							);

							return Storage::changes();
						}
					);
				}
			);
			if ( 0 === $updated ) {
				// Another worker or Runner::maintain() incremented attempt_token while this attempt ran.
				return null;
			}

			return array(
				'id'       => $id,
				'state'    => 'done',
				'attempts' => $attempt,
			);
		} catch ( \Throwable $e ) {
			if ( $committed ) {
				// The completion update is committed; retrying would repeat the job.
				error_log( '[spacepress] job ' . $id . ': a commit callback failed: ' . $e->getMessage() );

				return array(
					'id'       => $id,
					'state'    => 'done',
					'attempts' => $attempt,
				);
			}

			return self::fail( $locked, $attempt, $e, $token );
		} finally {
			$db->setActor( $previous );
		}
	}

	/** @return array{id: string, state: string, attempts: int, error: string}|null null when fenced by a newer attempt */
	private static function fail( array $row, int $attempt, \Throwable $e, int $token ): ?array {
		$id      = (string) $row['id'];
		$error   = mb_substr( $e::class . ': ' . $e->getMessage(), 0, 2000, 'UTF-8' );
		$retries = self::retries( (string) $row['job'] );
		$dead    = $attempt >= $retries;
		$runAt   = Js::iso( Js::now() + 1000 * self::BACKOFF[ min( $attempt, count( self::BACKOFF ) ) - 1 ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$updated = db()->transaction(
			static function () use ( $id, $attempt, $error, $dead, $runAt, $token ): int { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				Storage::run(
					$dead
					? 'UPDATE {jobs} SET "state" = \'dead\', "attempts" = ?, "lastError" = ?, "dedupe" = NULL, "lockedAt" = NULL, "doneAt" = ? WHERE "id" = ? AND "state" = \'running\' AND "attempt_token" = ?'
					: 'UPDATE {jobs} SET "state" = \'failed\', "attempts" = ?, "lastError" = ?, "runAt" = ?, "dedupe" = NULL, "lockedAt" = NULL WHERE "id" = ? AND "state" = \'running\' AND "attempt_token" = ?',
					array( $attempt, $error, $dead ? Js::iso( Js::now() ) : $runAt, $id, $token ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				);
				$changed = Storage::changes();
				if ( $changed > 0 && ! $dead ) {
					ActionSchedulerQueue::schedule( $id, $runAt ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
				}

				return $changed;
			}
		);
		if ( 0 === $updated ) {
			return null;
		}

		return array(
			'id'       => $id,
			'state'    => $dead ? 'dead' : 'failed',
			'attempts' => $attempt,
			'error'    => $error,
		);
	}

	/**
	 * Waiting (pending or failed) jobs that have no `sp_job` action at all get one, at their runAt.
	 * This finds jobs queued before Action Scheduler was ready in a request that died, and jobs
	 * whose actions someone deleted. A job with any action, even one an administrator
	 * cancelled in Tools > Scheduled Actions, is left alone (`wp spacepress jobs cancel` cancels a job).
	 * At most $max jobs per call, in pages of 100 in runAt order (the jobs table's `due` index).
	 *
	 * @return int jobs given an action
	 */
	public static function recover( int $max = 1000 ): int {
		$recovered = 0;
		$cursor    = null;
		do {
			$page = Storage::run(
				'SELECT "id", "runAt" FROM {jobs} WHERE ' . self::orphan()
				. ( null === $cursor ? '' : ' AND ("runAt" > ? OR ("runAt" = ? AND "id" > ?))' ) . ' ORDER BY "runAt", "id" LIMIT 100',
				array( ...self::ORPHAN_ARGS, ...( null === $cursor ? array() : array( $cursor['runAt'], $cursor['runAt'], $cursor['id'] ) ) )
			);
			foreach ( $page as $row ) {
				$recovered += self::ensureDelivery( (string) $row['id'] );
			}
			$cursor = array() === $page ? null : $page[ count( $page ) - 1 ];
			$max   -= count( $page );
		} while ( count( $page ) === 100 && $max > 0 );

		return $recovered;
	}

	/** Gives waiting job $id its action at its runAt unless it has one, under its row lock: 1 if it did. */
	public static function ensureDelivery( string $id ): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		return db()->transaction(
			static function () use ( $id ): int {
				$job = Storage::run( 'SELECT "runAt" FROM {jobs} WHERE "id" = ? AND ' . self::orphan() . Storage::forUpdate(), array( $id, ...self::ORPHAN_ARGS ) )[0] ?? null;
				if ( null === $job ) {
					return 0;
				}
				ActionSchedulerQueue::schedule( $id, (string) $job['runAt'] );

				return 1;
			}
		);
	}

	/** orphan()'s parameters: the `{"id":"<uuid>"}` Action Scheduler stores as a delivery's args, around the id. */
	private const ORPHAN_ARGS = array( '{"id":"', '"}' );

	/** A waiting job with no `sp_job` action of any status (args as Action Scheduler stores them, on its index). */
	private static function orphan(): string {
		global $wpdb;

		// The JSON's quotes are parameters (ORPHAN_ARGS): Storage::sql makes every `"` an identifier quote.
		return '"state" IN (\'pending\', \'failed\') AND NOT EXISTS (SELECT 1 FROM "' . $wpdb->prefix . 'actionscheduler_actions" a WHERE a."hook" = \''
			. ActionSchedulerQueue::HOOK . '\' AND a."args" = CONCAT(?, {jobs}."id", ?))';
	}

	private static function retries( string $job ): int {
		try {
			return max( 1, (int) ( Jobs::spec( $job )['retries'] ?? self::DEFAULT_RETRIES ) );
		} catch ( \LogicException ) {
			return 1; // the job was removed from the config: one failure is final
		}
	}

	/**
	 * Re-queue up to $limit jobs that have stayed `running` past STUCK_MS, bumping `attempt_token`
	 * so a slow worker whose lock expired cannot write a late `done` or `failed` transition over the
	 * re-queued row or a newer attempt. Must run inside a transaction.
	 */
	public static function requeueStuck( int $now, int $limit = self::STUCK_REQUEUE_LIMIT ): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		$limit    = max( 1, $limit );
		$stuck    = Storage::run(
			'SELECT "id", "attempt_token" FROM {jobs} WHERE "state" = \'running\' AND "lockedAt" < ? ORDER BY "lockedAt", "id" LIMIT ' . $limit . Storage::forUpdate(),
			array( Js::iso( $now - self::STUCK_MS ) )
		);
		$requeued = 0;
		$now_iso  = Js::iso( $now );
		foreach ( $stuck as $row ) {
			Storage::run(
				'UPDATE {jobs} SET "state" = \'pending\', "lockedAt" = NULL, "runAt" = ?, "attempt_token" = "attempt_token" + 1 WHERE "id" = ? AND "state" = \'running\' AND "attempt_token" = ?',
				array( $now_iso, $row['id'], (int) ( $row['attempt_token'] ?? 0 ) )
			);
			if ( Storage::changes() > 0 ) {
				ActionSchedulerQueue::schedule( (string) $row['id'], $now_iso );
				++$requeued;
			}
		}

		return $requeued;
	}

	/**
	 * Housekeeping, run by Action Scheduler's hourly action: give waiting jobs without an action one
	 * (recover), re-queue jobs whose runner died mid-run (bumping attempt_token), sweep receipts older
	 * than 7 days in a bounded batch, and promote any due scheduled rows.
	 *
	 * @return array{recovered: int, requeued: int, swept: int}
	 */
	public static function maintain(): array {
		$recovered = self::recover();
		$now       = Js::now();

		$result = db()->transaction(
			static function () use ( $now, $recovered ): array {
				$requeued = self::requeueStuck( $now, self::STUCK_REQUEUE_LIMIT );
				Storage::run(
					'DELETE FROM {receipts} WHERE "createdAt" < ? LIMIT ' . self::RECEIPT_SWEEP_LIMIT,
					array( Js::iso( $now - self::RECEIPT_TTL_MS ) )
				);

				return array(
					'recovered' => $recovered,
					'requeued'  => $requeued,
					'swept'     => Storage::changes(),
				);
			}
		);
		$plugin = \SpacePress\Wp\Plugin::instance();
		if ( null !== $plugin ) {
			\SpacePress\Wp\Retention::sweep( $plugin );
			$plugin->app()->db->transaction( static fn () => $plugin->app()->db->promoteDue() );
		}

		return $result;
	}
}
