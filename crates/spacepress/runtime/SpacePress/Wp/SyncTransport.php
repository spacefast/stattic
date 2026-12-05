<?php

declare(strict_types=1);

namespace SpacePress\Wp;

use SpacePress\App;
use SpacePress\Db;
use SpacePress\HttpError;
use SpacePress\Js;
use SpacePress\Live\Module as LiveModule;
use SpacePress\Live\Versions;
use SpacePress\Seam;
use SpacePress\Viewer;

/**
 * Progressive sync transports for reactive client queries and `<Live>` regions:
 *
 * - **Pressable / stateless PHP default (`GET /wp-json/spacepress/v1/_sync?topics=tasks:14,buckets:3`):**
 *   Checks viewer-authorized monotonic topic revisions (from WP object cache with DB fallback).
 *   Answers `304 Not Modified` when every subscribed topic is unchanged, or `200 OK` with changed
 *   topic revisions (and optional batched query results) when any topic bumped.
 *
 * - **Spacefast SSE opt-in (`GET /wp-json/spacepress/v1/_events?topics=...`, gated by `SP_SSE_ENABLED`):**
 *   Streams `text/event-stream` invalidation frames whenever a subscribed topic revision increments,
 *   with a bounded stream duration so PHP workers never pin indefinitely and browsers reconnect via
 *   `EventSource` / `Last-Event-ID` or fall back to `_sync`.
 */
final class SyncTransport {

	public const ROUTE_SYNC              = '_sync';
	public const ROUTE_EVENTS            = '_events';
	public const HEADER_REVISIONS        = 'X-SpacePress-Revisions';
	public const MAX_TOPICS              = 32;
	public const DEFAULT_SSE_MAX_SECONDS = 25;
	public const MAX_SSE_SECONDS         = 55;
	public const DEFAULT_SSE_INTERVAL_MS = 250;

	/** Whether Server-Sent Events (`/_events`) are enabled for this host. */
	public static function sse_enabled(): bool {
		$enabled = ( defined( 'SP_SSE_ENABLED' ) && (bool) SP_SSE_ENABLED )
			|| in_array( strtolower( (string) getenv( 'SP_SSE_ENABLED' ) ), array( '1', 'true', 'yes', 'on' ), true );
		if ( function_exists( 'apply_filters' ) ) {
			$enabled = (bool) apply_filters( 'sp_sse_enabled', $enabled );
		}

		return $enabled;
	}

	/**
	 * Parse a `topics` query value like `"tasks:14,buckets:3"` (or `"tasks,buckets:3"`) into a
	 * sorted map `topic => last_seen_revision`.
	 *
	 * @return array<string, int>
	 */
	public static function parse_topics( string $raw ): array {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			throw HttpError::invalidInput( 'topics must be a non-empty comma-separated list like "tasks:0"', '/topics' );
		}
		$parts  = explode( ',', $trimmed );
		$topics = array();
		foreach ( $parts as $part ) {
			$item = trim( $part );
			if ( '' === $item ) {
				continue;
			}
			$colon = strrpos( $item, ':' );
			// Support `wp:comments` (no revision) and `wp:comments:5` (with revision).
			if ( false !== $colon && preg_match( '/^\d{1,18}$/', substr( $item, $colon + 1 ) ) === 1 ) {
				$name = substr( $item, 0, $colon );
				$rev  = (int) substr( $item, $colon + 1 );
			} else {
				$name = $item;
				$rev  = 0;
			}
			if ( '' === $name || preg_match( '/^[a-zA-Z0-9_:-]{1,128}$/', $name ) !== 1 ) {
				throw HttpError::invalidInput( "Invalid topic name '$item'", '/topics' );
			}
			$topics[ $name ] = $rev;
			if ( count( $topics ) > self::MAX_TOPICS ) {
				throw HttpError::invalidInput( 'At most ' . self::MAX_TOPICS . ' topics per request', '/topics' );
			}
		}
		if ( array() === $topics ) {
			throw HttpError::invalidInput( 'topics must contain at least one topic', '/topics' );
		}
		ksort( $topics, SORT_STRING );

		return $topics;
	}

	/**
	 * Format a `topic => revision` map into the compact wire header (`buckets:4,tasks:15`).
	 *
	 * @param array<string, int> $revisions
	 */
	public static function format_revisions_header( array $revisions ): string {
		if ( array() === $revisions ) {
			return '';
		}
		ksort( $revisions, SORT_STRING );
		$parts = array();
		foreach ( $revisions as $topic => $rev ) {
			$parts[] = $topic . ':' . (int) $rev;
		}

		return implode( ',', $parts );
	}

	/**
	 * Format one Server-Sent Events frame (`id`, `event`, `data`).
	 *
	 * @param array<string, mixed> $data
	 */
	public static function format_sse_event( string $event, array $data, ?string $id = null ): string {
		$frame = '';
		if ( null !== $id && '' !== $id ) {
			$frame .= 'id: ' . str_replace( array( "\r", "\n" ), '', $id ) . "\n";
		}
		$frame .= 'event: ' . str_replace( array( "\r", "\n" ), '', $event ) . "\n";
		$json   = (string) json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$frame .= 'data: ' . $json . "\n\n";

		return $frame;
	}

	/**
	 * Resolve and authorize every requested topic for `$viewer`, returning their current revisions.
	 *
	 * Throws `401`/`403` if `$viewer` may not read any requested topic, or `404` for unknown topics.
	 * Collections with row-level filters or field masks (where a shared counter would leak writes
	 * to unreadable rows) are listed under `uncached` instead of exposing their raw counter.
	 *
	 * @param list<string> $topics
	 * @return array{revisions: array<string, int>, uncached: list<string>}
	 */
	public static function viewer_revisions( Db $db, Viewer $viewer, array $topics, bool $bypass_local_cache = false ): array {
		$store = $db->store();
		if ( ! $store instanceof CompositeStore ) {
			throw new \LogicException( 'Sync transport needs the WordPress store' );
		}
		$pairs      = array();
		$topic_keys = array();
		$uncached   = array();
		foreach ( $topics as $topic ) {
			if ( 'wp:comments' === $topic ) {
				$pairs[]      = array( 'wp:comments', Versions::ALL );
				$topic_keys[] = 'wp:comments';
				continue;
			}
			$collection = LiveModule::collection_for_key( $db, $topic );
			if ( null === $collection ) {
				throw new HttpError( 404, 'not_found', "Unknown topic '$topic'", '/topics' );
			}
			$spec = $db->schema()->collection( $collection );
			if ( ! ( $spec['api']['list'] ?? false ) && ! ( $spec['api']['get'] ?? false ) ) {
				throw new HttpError( 405, 'method_not_allowed', "Subscriptions are disabled for '$topic'", '/topics' );
			}
			// Throws 401/403 when the viewer is denied read access to the collection.
			$scope = LiveModule::scope_for_viewer( $db, $viewer, $collection );
			if ( null === $scope ) {
				$uncached[] = $topic;
				continue;
			}
			$pairs[]      = array( $collection, $scope );
			$topic_keys[] = $topic;
		}
		$revisions = array();
		if ( array() !== $pairs ) {
			$values = Versions::read_fast( $store->db, $pairs, $bypass_local_cache );
			foreach ( $topic_keys as $i => $topic ) {
				$revisions[ $topic ] = $values[ $i ] ?? 0;
			}
		}
		ksort( $revisions, SORT_STRING );
		sort( $uncached );

		return array(
			'revisions' => $revisions,
			'uncached'  => $uncached,
		);
	}

	/**
	 * Build the piggybacked `X-SpacePress-Revisions` header value for topic revisions bumped during
	 * the current request that `$viewer` is authorized to observe, or `null` when none apply.
	 */
	public static function viewer_bumps_header( Db $db, ?Viewer $viewer ): ?string {
		$bumps = Versions::request_bumps();
		if ( array() === $bumps || null === $viewer ) {
			return null;
		}
		$collections = $db->schema()->collections();
		$visible     = array();
		foreach ( $bumps as $pair => $version ) {
			$parts = explode( "\0", $pair, 2 );
			if ( count( $parts ) !== 2 ) {
				continue;
			}
			[$collection, $scope] = $parts;
			if ( 'wp:comments' === $collection ) {
				$visible['wp:comments'] = $version;
				continue;
			}
			if ( ! isset( $collections[ $collection ] ) ) {
				continue;
			}
			$spec = $collections[ $collection ];
			if ( ! ( $spec['api']['list'] ?? false ) && ! ( $spec['api']['get'] ?? false ) ) {
				continue;
			}
			try {
				$allowed_scope = LiveModule::scope_for_viewer( $db, $viewer, $collection );
			} catch ( HttpError | \SpacePress\JsError | \LogicException ) {
				continue;
			}
			if ( null !== $allowed_scope && $allowed_scope === $scope ) {
				$key             = (string) ( $spec['key'] ?? $collection );
				$visible[ $key ] = $version;
			}
		}
		if ( array() === $visible ) {
			return null;
		}

		return self::format_revisions_header( $visible );
	}

	/**
	 * `GET`/`HEAD`/`POST /wp-json/spacepress/v1/_sync?topics=tasks:14,buckets:3`
	 *
	 * Returns `304 Not Modified` when all subscribed topics are unchanged (zero query execution),
	 * or `200 OK` JSON with updated topic revisions (and optional batched query results).
	 *
	 * @param array<string, mixed> $query
	 * @return array{int, array<string, string>, string}
	 */
	public static function serve_sync( Plugin $plugin, string $method, array $query, string $body ): array {
		App::allow( $method, array( 'GET', 'HEAD', 'POST' ) );
		$viewer  = CoreAccess::viewer() ?? throw new HttpError( 403, 'suspended', 'This account is suspended' );
		$db      = $plugin->app()->db;
		$queries = null;

		if ( 'POST' === $method ) {
			if ( strlen( $body ) > LiveModule::MAX_BODY ) {
				throw new HttpError( 413, 'payload_too_large', 'A sync request is at most ' . LiveModule::MAX_BODY . ' bytes' );
			}
			try {
				$input = Seam::container( Js::decodeJson( '' === trim( $body ) ? '{}' : $body ) );
			} catch ( \JsonException $e ) {
				throw new HttpError( 400, 'invalid_json', 'Request body is not valid JSON: ' . $e->getMessage() );
			}
			if ( ! is_array( $input ) ) {
				throw HttpError::invalidInput( 'Request body must be a JSON object', '' );
			}
			$wanted = self::topics_from_input( $input['topics'] ?? ( $query['topics'] ?? '' ) );
			if ( isset( $input['queries'] ) ) {
				$raw_queries = Seam::container( $input['queries'] );
				if ( ! is_array( $raw_queries ) || ! array_is_list( $raw_queries ) ) {
					throw HttpError::invalidInput( 'queries must be a list', '/queries' );
				}
				if ( count( $raw_queries ) > LiveModule::MAX_QUERIES ) {
					throw HttpError::invalidInput( 'At most ' . LiveModule::MAX_QUERIES . ' queries per request', '/queries' );
				}
				$queries = $raw_queries;
			}
		} else {
			$wanted = self::parse_topics( is_string( $query['topics'] ?? null ) ? $query['topics'] : '' );
			if ( isset( $query['queries'] ) && is_string( $query['queries'] ) && '' !== trim( $query['queries'] ) ) {
				if ( strlen( $query['queries'] ) > LiveModule::MAX_BODY ) {
					throw new HttpError( 413, 'payload_too_large', 'A sync request is at most ' . LiveModule::MAX_BODY . ' bytes' );
				}
				try {
					$decoded = Seam::container( Js::decodeJson( $query['queries'] ) );
				} catch ( \JsonException $e ) {
					throw new HttpError( 400, 'invalid_json', 'queries parameter is not valid JSON: ' . $e->getMessage() );
				}
				if ( ! is_array( $decoded ) || ! array_is_list( $decoded ) ) {
					throw HttpError::invalidInput( 'queries must be a JSON array', '/queries' );
				}
				if ( count( $decoded ) > LiveModule::MAX_QUERIES ) {
					throw HttpError::invalidInput( 'At most ' . LiveModule::MAX_QUERIES . ' queries per request', '/queries' );
				}
				$queries = $decoded;
			}
		}

		$snapshot  = self::viewer_revisions( $db, $viewer, array_keys( $wanted ) );
		$revisions = $snapshot['revisions'];
		$uncached  = $snapshot['uncached'];
		$changed   = $uncached;
		foreach ( $revisions as $topic => $current ) {
			if ( ( $wanted[ $topic ] ?? -1 ) !== $current ) {
				$changed[] = $topic;
			}
		}
		sort( $changed );

		$rev_header = self::format_revisions_header( $revisions );
		$viewer_tag = (string) ( $viewer->user['id'] ?? 0 ) . ':' . (string) ( $viewer->user['role'] ?? '' );
		$etag       = 'W/"sp-sync-' . substr( hash( 'sha256', $viewer_tag . '|' . $rev_header . '|' . implode( ',', $uncached ) ), 0, 16 ) . '"';
		$headers    = array(
			'Cache-Control' => 'private, no-store',
			'Vary'          => 'Origin, Cookie, Authorization',
			'ETag'          => $etag,
		);
		if ( '' !== $rev_header ) {
			$headers[ self::HEADER_REVISIONS ] = $rev_header;
		}

		// Lightweight 304 fast path when all requested topics match their known revisions.
		$if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) && is_string( $_SERVER['HTTP_IF_NONE_MATCH'] )
			? trim( $_SERVER['HTTP_IF_NONE_MATCH'] )
			: '';
		if ( ( 'GET' === $method || 'HEAD' === $method ) && null === $queries && array() === $changed && array() === $uncached ) {
			return array( 304, $headers, '' );
		}
		if ( ( 'GET' === $method || 'HEAD' === $method ) && null === $queries && '' !== $if_none_match && $if_none_match === $etag && array() === $uncached ) {
			return array( 304, $headers, '' );
		}

		$poll    = array_map( 'intval', array_intersect_key( (array) apply_filters( 'sp_live_poll', LiveModule::POLL ), LiveModule::POLL ) + LiveModule::POLL );
		$payload = array(
			'revisions' => (object) $revisions,
			'changed'   => $changed,
			'uncached'  => $uncached,
			'transport' => self::sse_enabled() ? 'sse' : 'poll',
			'poll'      => $poll,
		);

		$headers['Content-Type'] = 'application/json; charset=utf-8';
		if ( null === $queries || array() === $queries ) {
			return array(
				200,
				$headers,
				(string) json_encode( array( 'data' => $payload ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			);
		}

		$results = LiveModule::evaluate( $db, $viewer, $queries );
		$parts   = array_map(
			static function ( array $r ): string {
				$json = $r['json'] ?? null;
				unset( $r['json'], $r['data'] );
				$head = (string) json_encode( $r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

				return null === $json ? $head : substr( $head, 0, -1 ) . ',"data":' . $json . '}';
			},
			$results
		);
		$base    = (string) json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return array(
			200,
			$headers,
			'{"data":' . substr( $base, 0, -1 ) . ',"results":[' . implode( ',', $parts ) . ']}}',
		);
	}

	/**
	 * `GET /wp-json/spacepress/v1/_events?topics=tasks:14,buckets:3`
	 *
	 * Spacefast opt-in Server-Sent Events invalidation stream. Enforces viewer authorization before
	 * opening the stream and bounds stream lifetime cleanly so browsers reconnect via `EventSource`.
	 *
	 * @param array<string, mixed> $query
	 * @return array{int, array<string, string>, string|\Closure}
	 */
	public static function serve_events( Plugin $plugin, string $method, array $query ): array {
		App::allow( $method, array( 'GET', 'HEAD' ) );
		if ( ! self::sse_enabled() ) {
			throw new HttpError( 501, 'sse_disabled', 'Server-Sent Events transport is not enabled on this host' );
		}
		$viewer = CoreAccess::viewer() ?? throw new HttpError( 403, 'suspended', 'This account is suspended' );
		$db     = $plugin->app()->db;
		$wanted = self::parse_topics( is_string( $query['topics'] ?? null ) ? $query['topics'] : '' );

		// Honor `Last-Event-ID` on automatic EventSource reconnects.
		$last_id = isset( $_SERVER['HTTP_LAST_EVENT_ID'] ) && is_string( $_SERVER['HTTP_LAST_EVENT_ID'] )
			? trim( $_SERVER['HTTP_LAST_EVENT_ID'] )
			: '';
		if ( '' !== $last_id ) {
			try {
				$reconnected = self::parse_topics( $last_id );
				foreach ( $wanted as $topic => $rev ) {
					if ( isset( $reconnected[ $topic ] ) ) {
						$wanted[ $topic ] = $reconnected[ $topic ];
					}
				}
			} catch ( HttpError ) {
				// Ignore malformed Last-Event-ID and use query topics.
			}
		}

		// Authorize every topic BEFORE switching to text/event-stream.
		$initial = self::viewer_revisions( $db, $viewer, array_keys( $wanted ), true );

		$max_seconds = defined( 'SP_SSE_MAX_SECONDS' ) ? (int) SP_SSE_MAX_SECONDS : self::DEFAULT_SSE_MAX_SECONDS;
		if ( function_exists( 'apply_filters' ) ) {
			$max_seconds = (int) apply_filters( 'sp_sse_max_seconds', $max_seconds );
		}
		if ( ( $query['once'] ?? null ) === '1' ) {
			$max_seconds = 0;
		}
		$max_seconds  = max( 0, min( self::MAX_SSE_SECONDS, $max_seconds ) );
		$php_max_exec = (int) ini_get( 'max_execution_time' );
		if ( $php_max_exec > 5 ) {
			$max_seconds = min( $max_seconds, $php_max_exec - 5 );
		}

		$interval_ms = self::DEFAULT_SSE_INTERVAL_MS;
		if ( function_exists( 'apply_filters' ) ) {
			$interval_ms = (int) apply_filters( 'sp_sse_interval_ms', $interval_ms );
		}
		$interval_ms = max( 10, min( 5000, $interval_ms ) );

		$headers = array(
			'Content-Type'      => 'text/event-stream; charset=utf-8',
			'Cache-Control'     => 'private, no-cache, no-store, no-transform',
			'X-Accel-Buffering' => 'no',
			'Vary'              => 'Origin, Cookie, Authorization',
		);

		$topic_names = array_keys( $wanted );
		$stream      = static function () use ( $db, $viewer, $topic_names, $wanted, $initial, $max_seconds, $interval_ms ): void {
			if ( function_exists( 'session_status' ) && PHP_SESSION_ACTIVE === session_status() ) {
				session_write_close();
			}
			echo "retry: 2000\n\n";

			$known    = $wanted;
			$snapshot = $initial;
			$changed  = self::diff_revisions( $known, $snapshot['revisions'], $snapshot['uncached'] );
			$event_id = self::format_revisions_header( $snapshot['revisions'] );
			if ( array() !== $changed ) {
				echo self::format_sse_event(
					'invalidate',
					array(
						'revisions' => (object) $snapshot['revisions'],
						'changed'   => $changed,
						'uncached'  => $snapshot['uncached'],
					),
					'' !== $event_id ? $event_id : null
				);
				foreach ( $snapshot['revisions'] as $t => $v ) {
					$known[ $t ] = $v;
				}
			} else {
				echo self::format_sse_event(
					'ready',
					array(
						'revisions' => (object) $snapshot['revisions'],
					),
					'' !== $event_id ? $event_id : null
				);
			}
			self::flush_output();

			if ( $max_seconds <= 0 || array() === $snapshot['revisions'] ) {
				return;
			}

			$deadline       = microtime( true ) + $max_seconds;
			$last_keepalive = microtime( true );
			while ( microtime( true ) < $deadline ) {
				if ( function_exists( 'connection_aborted' ) && 1 === connection_aborted() ) {
					break;
				}
				usleep( $interval_ms * 1000 );
				try {
					$current = self::viewer_revisions( $db, $viewer, $topic_names, true );
				} catch ( HttpError ) {
					echo self::format_sse_event( 'error', array( 'code' => 'unauthorized' ) );
					self::flush_output();
					break;
				}
				$diff = self::diff_revisions( $known, $current['revisions'], array() );
				if ( array() !== $diff ) {
					$id = self::format_revisions_header( $current['revisions'] );
					echo self::format_sse_event(
						'invalidate',
						array(
							'revisions' => (object) $current['revisions'],
							'changed'   => $diff,
							'uncached'  => $current['uncached'],
						),
						'' !== $id ? $id : null
					);
					foreach ( $current['revisions'] as $t => $v ) {
						$known[ $t ] = $v;
					}
					$last_keepalive = microtime( true );
					self::flush_output();
				} elseif ( microtime( true ) - $last_keepalive >= 10.0 ) {
					echo ": keepalive\n\n";
					$last_keepalive = microtime( true );
					self::flush_output();
				}
			}
		};

		return array( 200, $headers, $stream );
	}

	/**
	 * @param mixed $raw String `"tasks:14"` or associative array `['tasks' => 14]`
	 * @return array<string, int>
	 */
	private static function topics_from_input( mixed $raw ): array {
		$raw = Seam::container( $raw );
		if ( is_string( $raw ) ) {
			return self::parse_topics( $raw );
		}
		if ( ! is_array( $raw ) || array() === $raw || array_is_list( $raw ) ) {
			throw HttpError::invalidInput( 'topics must be a comma-separated string or object map of topic => revision', '/topics' );
		}
		if ( count( $raw ) > self::MAX_TOPICS ) {
			throw HttpError::invalidInput( 'At most ' . self::MAX_TOPICS . ' topics per request', '/topics' );
		}
		$out = array();
		foreach ( $raw as $name => $rev ) {
			$name = (string) $name;
			if ( preg_match( '/^[a-zA-Z0-9_:-]{1,128}$/', $name ) !== 1 ) {
				throw HttpError::invalidInput( "Invalid topic name '$name'", '/topics' );
			}
			if ( ! is_int( $rev ) || $rev < 0 ) {
				throw HttpError::invalidInput( "Topic revision for '$name' must be a non-negative integer", '/topics' );
			}
			$out[ $name ] = $rev;
		}
		ksort( $out, SORT_STRING );

		return $out;
	}

	/**
	 * @param array<string, int> $known
	 * @param array<string, int> $current
	 * @param list<string>       $uncached
	 * @return list<string>
	 */
	private static function diff_revisions( array $known, array $current, array $uncached ): array {
		$changed = $uncached;
		foreach ( $current as $topic => $rev ) {
			if ( ( $known[ $topic ] ?? -1 ) !== $rev ) {
				$changed[] = $topic;
			}
		}
		$changed = array_values( array_unique( $changed ) );
		sort( $changed );

		return $changed;
	}

	private static function flush_output(): void {
		if ( function_exists( 'ob_get_level' ) && ob_get_level() > 0 ) {
			@ob_flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Output buffering may already be flushed in CLI/SAPI environments.
		}
		flush();
	}
}
