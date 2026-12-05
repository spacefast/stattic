<?php

declare(strict_types=1);

namespace SpacePress;

/**
 * The request's microtask queue (ECMA-262 HostEnqueuePromiseJob) and async-function bodies
 * on PHP Fibers. There is no event loop: the queue drains when the root awaits and at
 * handler end. See docs/decisions/2026-11-07-promises-generators-streams.md.
 */
final class JsJobs {

	/** @var \SplQueue<\Closure> */
	private static ?\SplQueue $queue = null;
	/** Rejected promises without a handler, in rejection order (HostPromiseRejectionTracker). */
	private static ?\SplObjectStorage $unhandled = null;
	/** Source site of the most recent suspending `await` in this request, for deadlock diagnostics. */
	private static string $last_site = '';

	public static function enqueue( \Closure $job ): void {
		( self::$queue ??= new \SplQueue() )->enqueue( $job );
	}

	public static function trackRejection( JsPromise $promise ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		( self::$unhandled ??= new \SplObjectStorage() )->offsetSet( $promise );
	}

	public static function untrackRejection( JsPromise $promise ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		self::$unhandled?->offsetUnset( $promise );
	}

	/** Runs queued jobs, including jobs they queue, until the queue is empty. */
	public static function drain(): void {
		$queue = self::$queue ??= new \SplQueue();
		while ( ! $queue->isEmpty() ) {
			( $queue->dequeue() )();
		}
	}

	/**
	 * Calls an async function body. It runs synchronously until its first `await` that suspends,
	 * then the returned promise settles when the body completes (AsyncFunctionStart).
	 */
	public static function async( \Closure $body, array $args = array() ): JsPromise {
		$promise = new JsPromise();
		$fiber   = new \Fiber(
			static function () use ( $body, $args, $promise ): void {
				try {
					$promise->resolve( $body( ...$args ) );
				} catch ( JsError $error ) {
					$promise->reject( Js::thrownValue( $error ) );
				}
			}
		);
		// The body keeps its viewer and once() scope across every await: the ones it started under,
		// or the ones bound when it suspended, whoever resumes it.
		$viewer     = new \ArrayObject( array( Seam::viewer() ) );
		$once_scope = new \ArrayObject( array( class_exists( Jobs\Receipts::class, false ) ? Jobs\Receipts::scope() : 0 ) );
		self::step( $fiber, static fn () => $fiber->start(), $viewer, $once_scope );
		return $promise;
	}

	private static int $depth = 0;

	/**
	 * A handler root. The outermost root starts on an empty queue and finishes it; a root
	 * called from another (a hook during an action) shares the caller's queue and settles in place
	 * without suspending the caller's fiber (so open SQL savepoints stay balanced).
	 */
	public static function run( \Closure $root, array $args ): mixed {
		if ( self::$depth > 0 ) {
			++self::$depth;
			try {
				$exec = static function () use ( $root, $args ): mixed {
					$result = $root( ...$args );
					return $result instanceof JsPromise ? self::settle( $result ) : $result;
				};
				return class_exists( Jobs\Receipts::class, false )
					? Jobs\Receipts::inFreshScope( $exec )
					: $exec();
			} finally {
				--self::$depth;
			}
		}
		self::$queue     = new \SplQueue();
		self::$unhandled = null;
		self::$last_site = '';
		++self::$depth;
		try {
			return self::finish( $root( ...$args ) );
		} finally {
			--self::$depth;
			self::$queue     = null;
			self::$unhandled = null;
			self::$last_site = '';
			if ( class_exists( Fetch::class, false ) ) {
				Fetch::reset();
			}
			if ( class_exists( Jobs\Receipts::class, false ) ) {
				Jobs\Receipts::reset();
			}
		}
	}

	/** An async function value: each call starts a new body. */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the method name used by compiled PHP.
	public static function asyncFunction( \Closure $body ): \Closure {
		return static fn ( mixed ...$args ): JsPromise => self::async( $body, $args );
	}

	/**
	 * Resumes a fiber and lets the value it suspended with (a promise) schedule the next resume.
	 *
	 * @param \ArrayObject<int, ?Viewer> $viewer     the body's viewer, updated at each suspension
	 * @param \ArrayObject<int, int>     $once_scope the body's once() scope, updated at each suspension
	 */
	private static function step( \Fiber $fiber, \Closure $resume, \ArrayObject $viewer, \ArrayObject $once_scope ): void {
		$run     = static function () use ( $resume, $viewer, $once_scope ): mixed {
			$awaited       = $resume();
			$viewer[0]     = Seam::viewer();
			$once_scope[0] = class_exists( Jobs\Receipts::class, false ) ? Jobs\Receipts::scope() : 0;
			return $awaited;
		};
		$awaited = Seam::asViewer(
			$viewer[0],
			static fn (): mixed => class_exists( Jobs\Receipts::class, false )
				? Jobs\Receipts::inScope( $once_scope[0], $run )
				: $run()
		);
		if ( $fiber->isTerminated() ) {
			return; }
		if ( ! $awaited instanceof JsPromise ) {
			throw new \LogicException( 'An async body suspended without a promise' );
		}
		$awaited->then(
			static function ( $value ) use ( $fiber, $viewer, $once_scope ): JsUndefined {
				self::step( $fiber, static fn () => $fiber->resume( array( false, $value ) ), $viewer, $once_scope );
				return JsUndefined::Value;
			},
			static function ( $reason ) use ( $fiber, $viewer, $once_scope ): JsUndefined {
				self::step( $fiber, static fn () => $fiber->resume( array( true, $reason ) ), $viewer, $once_scope );
				return JsUndefined::Value;
			},
			false,
		);
	}

	/**
	 * `await value`. Inside an async body this suspends its fiber until the promise settles
	 * (one job for a non-promise, as specified since ES2019). At the root it drives the queue.
	 */
	public static function await( mixed $value, string $site = '' ): mixed {
		$promise = JsPromise::from( $value );
		if ( '' !== $site ) {
			self::$last_site = $site;
		}
		if ( \Fiber::getCurrent() !== null ) {
			[$rejected, $result] = \Fiber::suspend( $promise );
			if ( $rejected ) {
				throw Js::throwable( $result ); }
			return $result;
		}
		return self::settle( $promise, $site );
	}

	/**
	 * The root's `await`: run jobs one at a time, in order, until the job that would resume the
	 * root runs. Jobs queued after that stay queued, exactly as they would behind the root's
	 * continuation. When no job is left, the timer seam runs one macrotask; when no timer is left
	 * either, nothing can settle the promise.
	 */
	public static function settle( JsPromise $promise, string $site = '' ): mixed {
		$resumed = false;
		$promise->then(
			static function () use ( &$resumed ): JsUndefined {
				$resumed = true;
				return JsUndefined::Value;
			},
			static function () use ( &$resumed ): JsUndefined {
				$resumed = true;
				return JsUndefined::Value;
			},
			false
		);
		$queue = self::$queue ??= new \SplQueue();
		while ( ! $resumed ) {
			if ( ! $queue->isEmpty() ) {
				( $queue->dequeue() )();
				continue;
			}
			if ( self::run_due_timer() ) {
				if ( self::has_pending_fetch() ) {
					Fetch::step( 0.0 );
				}
				continue;
			}
			if ( self::has_pending_fetch() ) {
				$timer_wait = self::next_timer_wait_ms();
				if ( null !== $timer_wait ) {
					$remaining_budget = Timers::remainingBudgetMs();
					if ( $timer_wait > 0.0 && $remaining_budget <= 0.0 ) {
						Fetch::step( 0.0 );
						if ( $queue->isEmpty() && self::has_pending_fetch() ) {
							Timers::chargeWait( $timer_wait );
						}
						continue;
					}
					$cap     = min( $timer_wait, $remaining_budget );
					$timeout = max( 0.001, min( $cap / 1000.0, 0.05 ) );
					$waited  = Fetch::step( $timeout );
					if ( $waited > 0.0 ) {
						Timers::chargeWait( $waited );
					}
				} else {
					Fetch::step( 0.05 );
				}
				continue;
			}
			if ( ! self::run_timer() ) {
				$at = '' !== $site ? $site : self::$last_site;
				throw new JsError( 'This promise can never settle: nothing left to run' . ( '' === $at ? '' : ' (awaited at ' . $at . ')' ), 'Error' );
			}
		}
		if ( $promise->state === JsPromise::REJECTED ) { // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
			throw Js::throwable( $promise->result );
		}
		return $promise->result;
	}

	/** One macrotask from the timer seam (agent 6's Timers), if it exists and has one due. */
	private static function run_timer(): bool {
		return class_exists( Timers::class ) && Timers::runNext();
	}

	private static function run_due_timer(): bool {
		return class_exists( Timers::class, false ) && Timers::runDue();
	}

	private static function next_timer_wait_ms(): ?float {
		return class_exists( Timers::class, false ) ? Timers::nextWaitMs() : null;
	}

	private static function has_pending_fetch(): bool {
		return class_exists( Fetch::class, false ) && Fetch::hasPending();
	}

	/**
	 * Handler end: run the root's result to completion, drain the queue, then refuse unhandled
	 * rejections (Node's default `--unhandled-rejections=throw`) and pending user timers.
	 */
	public static function finish( mixed $result ): mixed {
		if ( $result instanceof JsPromise ) {
			$result = self::settle( $result );
		}
		self::drain();
		$unhandled       = self::$unhandled;
		self::$unhandled = null;
		if ( null !== $unhandled && $unhandled->count() > 0 ) {
			$unhandled->rewind();
			$first = $unhandled->current();
			throw Js::throwable( $first->result );
		}
		if ( class_exists( Timers::class ) ) {
			Timers::assertNonePending();
		}
		return $result;
	}
}
