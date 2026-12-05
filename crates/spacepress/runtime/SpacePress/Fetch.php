<?php

declare(strict_types=1);

namespace SpacePress;

/**
 * The global `fetch(url, init?)`: concurrent outbound HTTPS via `curl_multi` + PHP Fibers.
 *
 * The policy: HTTPS only, no URL credentials, no `localhost` names, and no address in a private,
 * loopback, link-local, CGNAT, documentation, multicast or other special-purpose range, for IPv4
 * and IPv6 (IPv4-mapped and 6to4 forms unwrapped). Redirects are followed here, at most three, and
 * every hop is resolved and checked again, so a public URL cannot redirect into the network. The
 * connection is pinned to the checked address (CURLOPT_RESOLVE + CURLOPT_PREREQFUNCTION +
 * CURLINFO_PRIMARY_IP), so DNS cannot answer differently between the check and the connect.
 * Request and response bodies are capped at 1 MiB (16 MiB in jobs), and the whole call at 10 s
 * (60 s in jobs).
 *
 * `call()` returns a `JsPromise` that resolves to `FetchResponse` once response headers arrive,
 * with `res.body` streaming chunks from `CURLOPT_WRITEFUNCTION` into a `JsReadableStream`.
 * All failures reject with a `JsError` (`TypeError`, `AbortError`, or `TimeoutError`) carrying
 * an optional HTTP problem `errorCode` for uncaught responses.
 */
final class Fetch {

	public const TIMEOUT  = 10;
	public const MAX_BODY = 1048576;
	/** Relaxed limits inside background jobs (e.g. LLM / vision / bank API calls). */
	public const JOB_TIMEOUT    = 60;
	public const JOB_MAX_BODY   = 16777216;
	public const MAX_REDIRECTS  = 3;
	private static bool $in_job = false;

	/** Active curl_multi handle for concurrent outbound fetches in the current request. */
	private static ?\CurlMultiHandle $multi = null;
	/** @var array<int, \stdClass> spl_object_id(CurlHandle) => transfer state */
	private static array $transfers = array();

	/** Run `$fn` with background-job outbound fetch limits (`JOB_TIMEOUT`, `JOB_MAX_BODY`). */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Keep the existing public method signature.
	public static function inJob( callable $fn ): mixed {
		$previous     = self::$in_job;
		self::$in_job = true;
		try {
			return $fn();
		} finally {
			self::$in_job = $previous;
		}
	}

	public static function timeout(): int {
		return self::$in_job ? self::JOB_TIMEOUT : self::TIMEOUT;
	}

	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Keep the existing public method signature.
	public static function maxBody(): int {
		return self::$in_job ? self::JOB_MAX_BODY : self::MAX_BODY;
	}

	private const METHODS       = array( 'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS' );
	private const DROP_REQUEST  = array( 'connection', 'content-length', 'host', 'keep-alive', 'proxy-authorization', 'proxy-connection', 'te', 'trailer', 'transfer-encoding', 'upgrade' );
	private const DROP_RESPONSE = array( 'connection', 'keep-alive', 'proxy-authenticate', 'set-cookie', 'set-cookie2', 'te', 'trailer', 'transfer-encoding', 'upgrade' );
	/** Hosts the platform itself serves; a Space never reaches another Space through them. */
	private const INTERNAL = array( 'space.fast', 'view.fast', 'atomicsites.net' );
	/** [network, prefix] pairs of the IPv4 ranges fetch never connects to. */
	private const DENIED_V4 = array(
		array( '0.0.0.0', 8 ),
		array( '10.0.0.0', 8 ),
		array( '100.64.0.0', 10 ),
		array( '127.0.0.0', 8 ),
		array( '169.254.0.0', 16 ),
		array( '172.16.0.0', 12 ),
		array( '192.0.0.0', 24 ),
		array( '192.0.2.0', 24 ),
		array( '192.31.196.0', 24 ),
		array( '192.52.193.0', 24 ),
		array( '192.88.99.0', 24 ),
		array( '192.168.0.0', 16 ),
		array( '192.175.48.0', 24 ),
		array( '198.18.0.0', 15 ),
		array( '198.51.100.0', 24 ),
		array( '203.0.113.0', 24 ),
		array( '224.0.0.0', 3 ),
	);
	/** From DENIED_IPV6_NETWORKS. IPv4-mapped addresses are checked as IPv4 first. */
	private const DENIED_V6 = array(
		array( '::', 96 ),
		array( '::ffff:0:0', 96 ),
		array( '::ffff:0:0:0', 96 ),
		array( '64:ff9b::', 96 ),
		array( '64:ff9b:1::', 48 ),
		array( '100::', 64 ),
		array( '2001::', 23 ),
		array( '2001:db8::', 32 ),
		array( '2002::', 16 ),
		array( '2620:4f:8000::', 48 ),
		array( '3fff::', 20 ),
		array( '5f00::', 16 ),
		array( 'fc00::', 7 ),
		array( 'fe80::', 10 ),
		array( 'fec0::', 10 ),
		array( 'ff00::', 8 ),
	);

	/** @var null|\Closure(string): list<string> test seam for name resolution */
	public static ?\Closure $resolver = null;

	/** @var null|\Closure(\CurlHandle, string): void test seam to adjust handles for a local test origin */
	public static ?\Closure $configure_curl = null;

	/** Whether any outbound fetch transfers are currently in flight. */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Match JsJobs camelCase helpers.
	public static function hasPending(): bool {
		return array() !== self::$transfers;
	}

	/**
	 * Advance active `curl_multi` transfers, blocking up to `$timeout_sec` in `curl_multi_select()`
	 * when no immediate progress occurred. Returns the milliseconds spent waiting (0.0 when no
	 * blocking wait occurred).
	 */
	public static function step( float $timeout_sec = 0.05 ): float {
		if ( null === self::$multi || array() === self::$transfers ) {
			return 0.0;
		}
		$progressed = false;
		self::check_deadlines( $progressed );
		self::pump( $progressed );
		if ( $progressed || array() === self::$transfers || $timeout_sec <= 0.0 ) {
			return 0.0;
		}
		$now  = microtime( true );
		$wait = $timeout_sec;
		foreach ( self::$transfers as $transfer ) {
			$remaining = $transfer->deadline - $now;
			if ( $remaining < $wait ) {
				$wait = $remaining;
			}
		}
		$waited_ms = 0.0;
		if ( $wait > 0.0 ) {
			$before = microtime( true );
			$ready  = curl_multi_select( self::$multi, $wait );
			if ( -1 === $ready ) {
				usleep( 1000 );
			}
			$waited_ms = max( 0.0, ( microtime( true ) - $before ) * 1000.0 );
		}
		self::check_deadlines( $progressed );
		self::pump( $progressed );
		return $waited_ms;
	}

	/** Clean up any remaining in-flight cURL handles at request end. */
	public static function reset(): void {
		if ( null !== self::$multi ) {
			foreach ( self::$transfers as $transfer ) {
				self::detach_signal( $transfer );
				curl_multi_remove_handle( self::$multi, $transfer->curl );
			}
			curl_multi_close( self::$multi );
			self::$multi = null;
		}
		self::$transfers = array();
	}

	/**
	 * @param JsObject|array{method?: mixed, headers?: mixed, body?: mixed, redirect?: mixed, signal?: mixed}|JsUndefined|null $init
	 * @param list<string>|null $hosts a plugin's locked hosts: every hop must reach one of them
	 */
	public static function call( mixed $url, mixed $init = null, ?array $hosts = null ): JsPromise {
		try {
			if ( $url instanceof JsUrl ) {
				$url = (string) $url;
			}
			if ( ! is_string( $url ) ) {
				throw new JsError( 'fetch() needs a URL string or URL', 'TypeError' );
			}
			$init = $init instanceof JsObject ? $init->p : ( is_array( $init ) ? $init : array() );
			$init = array_filter( $init, static fn ( $v ): bool => JsUndefined::Value !== $v && null !== $v );
			// The compiler refuses other keys in written-out init objects; a computed init is checked here.
			$unknown = array_diff( array_keys( $init ), array( 'method', 'headers', 'body', 'redirect', 'signal' ) );
			if ( array() !== $unknown ) {
				throw new JsError( 'fetch() init option ' . reset( $unknown ) . ' isn\'t available in SpacePress code', 'TypeError' );
			}
			$signal = null;
			if ( isset( $init['signal'] ) ) {
				if ( ! $init['signal'] instanceof JsAbortSignal ) {
					throw new JsError( 'fetch() signal must be an AbortSignal', 'TypeError' );
				}
				$signal = $init['signal'];
				if ( $signal->aborted ) {
					return JsPromise::rejected( $signal->reason );
				}
			}
			if ( isset( $init['method'] ) && ! is_string( $init['method'] ) ) {
				throw new JsError( 'fetch() method must be a string', 'TypeError' );
			}
			$method = strtoupper( $init['method'] ?? 'GET' );
			if ( ! in_array( $method, self::METHODS, true ) ) {
				throw self::refuse( 'sp_fetch_method_denied', 'The fetch method is not permitted.' );
			}
			$redirect = $init['redirect'] ?? 'follow';
			if ( ! in_array( $redirect, array( 'follow', 'manual', 'error' ), true ) ) {
				throw new JsError( "fetch() redirect must be 'follow', 'manual' or 'error'", 'TypeError' );
			}
			$headers = self::request_headers( $init['headers'] ?? null );
			$max     = self::maxBody();
			$body    = self::extract_body( $init['body'] ?? null, $headers, $max );
			if ( null !== $body && strlen( $body ) > $max ) {
				throw self::refuse( 'sp_fetch_payload_too_large', 'The fetch request body is too large.' );
			}
			if ( null !== $body && in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
				throw new JsError( "Request with $method method cannot have body.", 'TypeError' );
			}
		} catch ( JsError $error ) {
			return JsPromise::rejected( Js::thrownValue( $error ) );
		}

		$deadline = microtime( true ) + self::timeout();
		return JsJobs::async(
			static function () use ( $url, $method, $headers, $body, $redirect, $hosts, $signal, $deadline, $max ): FetchResponse {
				for ( $hop = 0; ; $hop++ ) {
					if ( null !== $signal && $signal->aborted ) {
						throw Js::throwable( $signal->reason );
					}
					[$host, $port, $address] = self::target( $url, $hosts );
					$remaining               = $deadline - microtime( true );
					if ( $remaining <= 0.0 ) {
						throw self::refuse( 'sp_fetch_timeout', 'The fetch target did not answer in time.' );
					}
					$result = JsJobs::await(
						self::start_hop( $url, $host, $port, $address, $method, $headers, $body, $redirect, $hop, $deadline, $remaining, $max, $signal )
					);
					if ( $result instanceof FetchResponse ) {
						return $result;
					}
					// Redirect hop.
					$status   = $result['status'];
					$location = $result['location'];
					if ( 'error' === $redirect ) {
						throw self::refuse( 'sp_fetch_redirect_denied', 'The fetch target redirected and redirect is "error".' );
					}
					if ( $hop >= self::MAX_REDIRECTS ) {
						throw self::refuse( 'sp_fetch_too_many_redirects', 'The fetch target redirected too many times.' );
					}
					$url = self::resolveUrl( $url, $location );
					// Like browsers: 303, and 301/302 for POST, become GET without a body.
					if ( 303 === $status || ( in_array( $status, array( 301, 302 ), true ) && 'POST' === $method ) ) {
						$method = 'HEAD' === $method ? 'HEAD' : 'GET';
						$body   = null;
						unset( $headers['content-type'] );
					}
					// Credentials never follow a redirect to another origin: scheme, host and effective
					// port (scheme is always https here, so host and port decide).
					[$next_host, $next_port] = self::origin( $url );
					if ( $next_host !== $host || $next_port !== $port ) {
						unset( $headers['authorization'], $headers['cookie'] );
					}
				}
			}
		);
	}

	/**
	 * Extract bytes and default Content-Type for supported fetch() request bodies.
	 *
	 * @param array<string, string> $headers
	 */
	private static function extract_body( mixed $body, array &$headers, int $max_bytes ): ?string {
		if ( null === $body || JsUndefined::Value === $body ) {
			return null;
		}
		if ( $body instanceof JsUrlSearchParams ) {
			$headers['content-type'] ??= 'application/x-www-form-urlencoded;charset=UTF-8';
			return (string) $body;
		}
		if ( is_string( $body ) ) {
			$headers['content-type'] ??= 'text/plain;charset=UTF-8';
			return $body;
		}
		if ( $body instanceof JsFormData ) {
			[$boundary, $encoded]      = $body->encode( $max_bytes );
			$headers['content-type'] ??= 'multipart/form-data; boundary=' . $boundary;
			return $encoded;
		}
		if ( $body instanceof JsBlob ) {
			if ( '' !== $body->type ) {
				$headers['content-type'] ??= $body->type;
			}
			return $body->bytes;
		}
		if ( $body instanceof JsArrayBuffer ) {
			return $body->bytes;
		}
		if ( $body instanceof JsTypedArray || $body instanceof JsDataView ) {
			return $body->bytes();
		}
		throw new JsError( 'fetch() body must be a string, URLSearchParams, FormData, Blob, ArrayBuffer, or TypedArray', 'TypeError' );
	}

	/**
	 * `headers` as an object, an array of pairs or a Headers, validated as Headers does.
	 *
	 * @return array<string, string> lowercase names
	 */
	private static function request_headers( mixed $headers ): array {
		$out = array();
		foreach ( ( new FetchHeaders( $headers ) )->sorted() as $name => $value ) {
			if ( ! in_array( $name, self::DROP_REQUEST, true ) ) {
				$out[ $name ] = $value;
			}
		}

		return $out;
	}

	/** @return array{string, int, string} host, port and the checked address to connect to */
	public static function target( string $url, ?array $hosts = null ): array {
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || strtolower( $parts['scheme'] ?? '' ) !== 'https' || ! isset( $parts['host'] ) ) {
			throw self::refuse( 'sp_fetch_scheme_denied', 'fetch() reaches HTTPS URLs only.' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			throw self::refuse( 'sp_fetch_credentials_denied', 'fetch() URLs cannot carry credentials.' );
		}
		$host = self::host( $parts['host'] );
		if ( '' === $host || 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			throw self::refuse( 'sp_fetch_host_denied', 'The fetch host is not permitted.' );
		}
		if ( null !== $hosts && ! in_array( $host, $hosts, true ) ) {
			throw self::refuse( 'sp_fetch_host_denied', 'The fetch host is outside this plugin\'s grant.' );
		}
		foreach ( self::INTERNAL as $internal ) {
			if ( $host === $internal || str_ends_with( $host, '.' . $internal ) ) {
				throw self::refuse( 'sp_fetch_host_denied', 'The fetch host is not permitted.' );
			}
		}
		if ( self::is_blocked_by_wp( self::with_host( $url, $host ) ) ) {
			throw self::refuse( 'sp_fetch_blocked_host', 'The fetch host is blocked by WP_HTTP_BLOCK_EXTERNAL.' );
		}
		$port      = (int) ( $parts['port'] ?? 443 );
		$addresses = filter_var( $host, FILTER_VALIDATE_IP ) !== false ? array( $host ) : self::resolve( $host );
		if ( array() === $addresses ) {
			throw self::refuse( 'sp_fetch_upstream_unavailable', 'The fetch target could not be reached.' );
		}
		// Every address the name answers with must be public: a mixed answer is refused, not filtered.
		// `sp_fetch_allow_address` lets a trusted site plugin open one named internal target
		// (a test receiver, a sidecar); request input can never reach it.
		foreach ( $addresses as $address ) {
			$open = function_exists( 'apply_filters' ) && apply_filters( 'sp_fetch_allow_address', false, $address, $host, $port ) === true;
			if ( ! $open && ! self::allowed( $address ) ) {
				throw self::refuse( 'sp_fetch_address_denied', 'The fetch target address is not permitted.' );
			}
		}

		return array( $host, $port, $addresses[0] );
	}

	/** Honor WordPress's `WP_HTTP_BLOCK_EXTERNAL` / `WP_ACCESSIBLE_HOSTS` policy when `WP_Http` is loaded. */
	private static function is_blocked_by_wp( string $url ): bool {
		if ( function_exists( '_wp_http_get_object' ) ) {
			return (bool) _wp_http_get_object()->block_request( $url );
		}
		if ( class_exists( '\WP_Http', false ) ) {
			return (bool) ( new \WP_Http() )->block_request( $url );
		}
		return false;
	}

	/** @return list<string> */
	private static function resolve( string $host ): array {
		if ( null !== self::$resolver ) {
			return ( self::$resolver )( $host );
		}
		// A trusted plugin may answer for a name the site resolves privately; answers still pass
		// the address policy (and `sp_fetch_allow_address`).
		$answer = function_exists( 'apply_filters' ) ? apply_filters( 'sp_fetch_resolve', null, $host ) : null;
		if ( is_array( $answer ) ) {
			return array_values( array_filter( $answer, 'is_string' ) );
		}
		$out = array();
		foreach ( array( DNS_A, DNS_AAAA ) as $type ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- DNS failures use the empty-result path below.
			$records = @dns_get_record( $host, $type );
			foreach ( false === $records ? array() : $records as $record ) {
				$ip = $record['ip'] ?? $record['ipv6'] ?? null;
				if ( is_string( $ip ) ) {
					$out[] = $ip;
				}
			}
		}
		if ( array() === $out ) {
			$ip = gethostbyname( $host );
			if ( $ip !== $host ) {
				$out[] = $ip;
			}
		}

		return array_values( array_unique( $out ) );
	}

	public static function allowed( string $address ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Handle invalid addresses via the false return value.
		$packed = @inet_pton( $address );
		if ( false === $packed ) {
			return false;
		}
		if ( strlen( $packed ) === 16 && str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			$packed = substr( $packed, 12 );
		}
		$denied = strlen( $packed ) === 4 ? self::DENIED_V4 : self::DENIED_V6;
		foreach ( $denied as [$network, $prefix] ) {
			if ( self::contains( $packed, (string) inet_pton( $network ), $prefix ) ) {
				return false;
			}
		}

		return true;
	}

	private static function contains( string $address, string $network, int $prefix ): bool {
		$bytes = intdiv( $prefix, 8 );
		if ( strncmp( $address, $network, $bytes ) !== 0 ) {
			return false;
		}
		$bits = $prefix % 8;
		if ( 0 === $bits ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $bits ) ) & 0xff;

		return ( ord( $address[ $bytes ] ) & $mask ) === ( ord( $network[ $bytes ] ) & $mask );
	}

	/**
	 * Starts a single non-blocking HTTP hop on the shared `curl_multi` handle.
	 * Resolves once response headers arrive (either a FetchResponse with a streaming body, or a redirect descriptor).
	 *
	 * @param array<string, string> $headers
	 */
	private static function start_hop(
		string $url,
		string $host,
		int $port,
		string $address,
		string $method,
		array $headers,
		?string $body,
		string $redirect,
		int $hop,
		float $deadline,
		float $remaining,
		int $max_body,
		?JsAbortSignal $signal,
	): JsPromise {
		if ( ! function_exists( 'curl_multi_init' ) || ! function_exists( 'curl_init' ) ) {
			throw self::refuse( 'sp_fetch_upstream_unavailable', 'Outbound fetch needs the cURL extension to pin the checked address.' );
		}
		// The URL cURL sees names exactly the host the pin covers: `example.com.` and `EXAMPLE.com`
		// would otherwise miss the CURLOPT_RESOLVE entry and let cURL resolve the name itself.
		$pinned_url = self::with_host( $url, $host );
		$curl       = curl_init( $pinned_url );
		if ( false === $curl ) {
			throw self::refuse( 'sp_fetch_upstream_unavailable', 'The fetch target could not be reached.' );
		}

		$timeout_ms = max( 1, (int) ceil( $remaining * 1000 ) );
		$options    = array(
			CURLOPT_HEADER            => false,
			CURLOPT_RETURNTRANSFER    => false,
			CURLOPT_FOLLOWLOCATION    => false,
			CURLOPT_SSL_VERIFYPEER    => true,
			CURLOPT_SSL_VERIFYHOST    => 2,
			CURLOPT_USERAGENT         => 'SpacePress (WordPress)',
			CURLOPT_ENCODING          => '',
			CURLOPT_NOSIGNAL          => true,
			CURLOPT_PROXY             => '',
			CURLOPT_TIMEOUT_MS        => $timeout_ms,
			CURLOPT_CONNECTTIMEOUT_MS => $timeout_ms,
		);

		$ca_bundle = self::ca_bundle( $pinned_url );
		if ( null !== $ca_bundle ) {
			$options[ CURLOPT_CAINFO ] = $ca_bundle;
		}

		if ( 'HEAD' === $method ) {
			$options[ CURLOPT_NOBODY ]        = true;
			$options[ CURLOPT_CUSTOMREQUEST ] = 'HEAD';
		} elseif ( 'GET' === $method ) {
			$options[ CURLOPT_HTTPGET ]       = true;
			$options[ CURLOPT_CUSTOMREQUEST ] = 'GET';
		} else {
			$options[ CURLOPT_CUSTOMREQUEST ] = $method;
			if ( null !== $body ) {
				$options[ CURLOPT_POSTFIELDS ] = $body;
			} elseif ( 'POST' === $method ) {
				$options[ CURLOPT_POSTFIELDS ] = '';
			}
		}

		// Disable libcurl's automatic `Expect: 100-continue` delay on larger POST bodies,
		// and suppress its automatic `application/x-www-form-urlencoded` when Fetch has no media type.
		$raw_headers = array( 'Expect:' );
		if ( isset( $options[ CURLOPT_POSTFIELDS ] ) && ! isset( $headers['content-type'] ) ) {
			$raw_headers[] = 'Content-Type:';
		}
		foreach ( $headers as $name => $value ) {
			$raw_headers[] = "$name: $value";
		}
		$options[ CURLOPT_HTTPHEADER ] = $raw_headers;

		curl_setopt_array( $curl, $options );
		if ( ! self::pin( $curl, $host, $port, $address ) ) {
			throw self::refuse( 'sp_fetch_upstream_unavailable', 'Outbound fetch needs the cURL transport to pin the checked address.' );
		}
		if ( null !== self::$configure_curl ) {
			( self::$configure_curl )( $curl, $pinned_url );
		}

		$transfer                  = new \stdClass();
		$transfer->id              = spl_object_id( $curl );
		$transfer->curl            = $curl;
		$transfer->address         = $address;
		$transfer->url             = $url;
		$transfer->method          = $method;
		$transfer->redirect        = $redirect;
		$transfer->hop             = $hop;
		$transfer->deadline        = $deadline;
		$transfer->max_body        = $max_body;
		$transfer->status          = 0;
		$transfer->status_text     = '';
		$transfer->headers         = array();
		$transfer->headers_done    = false;
		$transfer->is_redirect     = false;
		$transfer->received        = 0;
		$transfer->size_exceeded   = false;
		$transfer->pin_failed      = false;
		$transfer->aborted         = false;
		$transfer->canceled        = false;
		$transfer->headers_promise = new JsPromise();
		$transfer->stream          = null;
		$transfer->enqueue         = null;
		$transfer->close           = null;
		$transfer->error           = null;
		$transfer->signal          = $signal;
		$transfer->abort_listener  = null;
		$transfer->progress        = false;

		curl_setopt(
			$curl,
			CURLOPT_HEADERFUNCTION,
			static function ( \CurlHandle $h, string $line ) use ( $transfer ): int {
				if ( $transfer->aborted || $transfer->canceled || $transfer->pin_failed ) {
					return 0;
				}
				$len = strlen( $line );
				if ( preg_match( '#\AHTTP/\S+ (\d{3})(?: ([^\r\n]*))?\r?\n?\z#', $line, $m ) === 1 ) {
					$transfer->status      = (int) $m[1];
					$transfer->status_text = $m[2] ?? '';
					$transfer->headers     = array();
					return $len;
				}
				if ( '' === trim( $line ) ) {
					if ( $transfer->status >= 200 && ! $transfer->headers_done ) {
						$primary = (string) curl_getinfo( $h, CURLINFO_PRIMARY_IP );
						if ( ! self::same_address( $primary, $transfer->address ) ) {
							$transfer->pin_failed = true;
							$transfer->progress   = true;
							return 0;
						}
						self::on_headers_complete( $transfer );
					}
					return $len;
				}
				if ( str_contains( $line, ':' ) ) {
					[$name, $value] = explode( ':', $line, 2 );
					$name           = strtolower( trim( $name ) );
					$value          = trim( $value );
					if ( ! in_array( $name, self::DROP_RESPONSE, true ) ) {
						$transfer->headers[ $name ] = isset( $transfer->headers[ $name ] )
							? $transfer->headers[ $name ] . ', ' . $value
							: $value;
					}
				}
				return $len;
			}
		);

		curl_setopt(
			$curl,
			CURLOPT_WRITEFUNCTION,
			static function ( \CurlHandle $h, string $data ) use ( $transfer ): int {
				if ( $transfer->aborted || $transfer->canceled || $transfer->pin_failed || $transfer->is_redirect ) {
					return 0;
				}
				$len = strlen( $data );
				if ( 0 === $len ) {
					return 0;
				}
				$transfer->received += $len;
				if ( $transfer->received > $transfer->max_body ) {
					$transfer->size_exceeded = true;
					$transfer->progress      = true;
					return 0;
				}
				if ( null !== $transfer->enqueue ) {
					$transfer->progress = true;
					( $transfer->enqueue )( JsTypedArray::fromBytes( $data ) );
				}
				return $len;
			}
		);

		if ( null !== $signal ) {
			$listener                 = static function () use ( $transfer, $signal ): void {
				self::abort_transfer( $transfer, $signal->reason );
			};
			$transfer->abort_listener = $listener;
			$signal->addEventListener( 'abort', $listener );
		}

		self::$multi ??= curl_multi_init();
		if ( CURLM_OK !== curl_multi_add_handle( self::$multi, $curl ) ) {
			self::detach_signal( $transfer );
			$transfer->headers_promise->reject(
				self::refuse( 'sp_fetch_upstream_unavailable', 'The fetch target could not be reached.' )
			);
			return $transfer->headers_promise;
		}
		self::$transfers[ $transfer->id ] = $transfer;

		// Kick off non-blocking connect immediately so parallel fetches overlap on the wire.
		$progressed = false;
		self::pump( $progressed );

		return $transfer->headers_promise;
	}

	private static function on_headers_complete( \stdClass $transfer ): void {
		$transfer->headers_done = true;
		$transfer->progress     = true;
		$status                 = $transfer->status;
		$location               = $transfer->headers['location'] ?? null;
		if ( 'manual' !== $transfer->redirect && in_array( $status, array( 301, 302, 303, 307, 308 ), true ) && is_string( $location ) ) {
			$transfer->is_redirect = true;
			$transfer->headers_promise->resolve(
				array(
					'status'   => $status,
					'location' => $location,
				)
			);
			return;
		}
		$null_body = 'HEAD' === $transfer->method || in_array( $status, array( 204, 205, 304 ), true );
		$stream    = $null_body ? null : self::make_stream( $transfer );
		$transfer->headers_promise->resolve(
			new FetchResponse(
				$status,
				$transfer->status_text,
				$transfer->url,
				$transfer->hop > 0,
				FetchHeaders::received( $transfer->headers ),
				$stream,
				true
			)
		);
	}

	private static function make_stream( \stdClass $transfer ): JsReadableStream {
		$stream           = new JsReadableStream(
			new JsObject(
				array(
					'start'  => static function ( mixed $controller ) use ( $transfer ): JsUndefined {
						$transfer->enqueue = $controller->p['enqueue'];
						$transfer->close   = $controller->p['close'];
						$transfer->error   = $controller->p['error'];
						return JsUndefined::Value;
					},
					'cancel' => static function () use ( $transfer ): JsUndefined {
						$transfer->canceled = true;
						self::remove_transfer( $transfer );
						return JsUndefined::Value;
					},
				)
			),
			new JsObject( array( 'highWaterMark' => 0 ) )
		);
		$transfer->stream = $stream;
		return $stream;
	}

	private static function pump( bool &$progressed ): void {
		if ( null === self::$multi || array() === self::$transfers ) {
			return;
		}
		$still_running = 0;
		do {
			$mrc = curl_multi_exec( self::$multi, $still_running );
		} while ( CURLM_CALL_MULTI_PERFORM === $mrc );

		foreach ( self::$transfers as $transfer ) {
			if ( $transfer->progress ) {
				$progressed         = true;
				$transfer->progress = false;
			}
			if ( $transfer->is_redirect ) {
				self::remove_transfer( $transfer );
				$progressed = true;
			}
		}

		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Standard curl_multi_info_read drain loop.
		while ( false !== ( $info = curl_multi_info_read( self::$multi ) ) ) {
			$progressed = true;
			self::finish_transfer( $info );
		}
	}

	private static function check_deadlines( bool &$progressed ): void {
		$now = microtime( true );
		foreach ( array_values( self::$transfers ) as $transfer ) {
			if ( $now >= $transfer->deadline ) {
				$progressed = true;
				self::abort_transfer(
					$transfer,
					self::refuse( 'sp_fetch_timeout', 'The fetch target did not answer in time.' )
				);
			}
		}
	}

	/** @param array{msg: int, result: int, handle: \CurlHandle} $info */
	private static function finish_transfer( array $info ): void {
		$curl = $info['handle'] ?? null;
		if ( ! $curl instanceof \CurlHandle ) {
			return;
		}
		$id       = spl_object_id( $curl );
		$transfer = self::$transfers[ $id ] ?? null;
		if ( null === $transfer ) {
			if ( null !== self::$multi ) {
				curl_multi_remove_handle( self::$multi, $curl );
			}
			return;
		}
		self::remove_transfer( $transfer );

		if ( $transfer->aborted || $transfer->canceled || $transfer->is_redirect ) {
			return;
		}

		$errno = $info['result'] ?? CURLE_OK;
		if ( $transfer->pin_failed ) {
			self::fail_transfer( $transfer, self::refuse( 'sp_fetch_upstream_unavailable', 'Outbound fetch needs the cURL transport to pin the checked address.' ) );
			return;
		}
		if ( $transfer->size_exceeded ) {
			self::fail_transfer( $transfer, self::refuse( 'sp_fetch_response_too_large', 'The fetch response is too large.' ) );
			return;
		}
		if ( CURLE_OK !== $errno ) {
			$error = CURLE_OPERATION_TIMEDOUT === $errno
				? self::refuse( 'sp_fetch_timeout', 'The fetch target did not answer in time.' )
				: self::refuse( 'sp_fetch_upstream_unavailable', 'The fetch target could not be reached.' );
			self::fail_transfer( $transfer, $error );
			return;
		}

		$primary = (string) curl_getinfo( $curl, CURLINFO_PRIMARY_IP );
		if ( ! self::same_address( $primary, $transfer->address ) ) {
			self::fail_transfer( $transfer, self::refuse( 'sp_fetch_upstream_unavailable', 'Outbound fetch needs the cURL transport to pin the checked address.' ) );
			return;
		}

		if ( ! $transfer->headers_done ) {
			self::on_headers_complete( $transfer );
		}
		if ( null !== $transfer->close ) {
			$close           = $transfer->close;
			$transfer->close = null;
			$close();
		}
	}

	private static function abort_transfer( \stdClass $transfer, mixed $reason ): void {
		if ( $transfer->aborted ) {
			return;
		}
		$transfer->aborted  = true;
		$transfer->progress = true;
		self::remove_transfer( $transfer );
		self::fail_transfer( $transfer, $reason );
	}

	private static function fail_transfer( \stdClass $transfer, mixed $reason ): void {
		if ( JsPromise::PENDING === $transfer->headers_promise->state ) {
			$transfer->headers_promise->reject( $reason );
		} elseif ( null !== $transfer->error ) {
			$error           = $transfer->error;
			$transfer->error = null;
			$error( $reason );
		}
	}

	private static function remove_transfer( \stdClass $transfer ): void {
		self::detach_signal( $transfer );
		if ( isset( self::$transfers[ $transfer->id ] ) ) {
			unset( self::$transfers[ $transfer->id ] );
			if ( null !== self::$multi ) {
				curl_multi_remove_handle( self::$multi, $transfer->curl );
			}
		}
	}

	private static function detach_signal( \stdClass $transfer ): void {
		if ( null !== $transfer->signal && null !== $transfer->abort_listener ) {
			$transfer->signal->removeEventListener( 'abort', $transfer->abort_listener );
			$transfer->abort_listener = null;
		}
	}

	/** Respect WordPress's CA bundle and `http_request_args` `sslcertificates` filter when loaded. */
	private static function ca_bundle( string $url ): ?string {
		$default = defined( 'ABSPATH' ) && defined( 'WPINC' )
			? ABSPATH . WPINC . '/certificates/ca-bundle.crt'
			: '';
		$path    = $default;
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'http_request_args', array( 'sslcertificates' => $default ), $url );
			if ( is_array( $filtered ) && is_string( $filtered['sslcertificates'] ?? null ) ) {
				$path = $filtered['sslcertificates'];
			}
		}
		return '' !== $path && is_file( $path ) ? $path : null;
	}

	/** The URL with its host replaced by the normalized one the address check and pin used. */
	private static function with_host( string $url, string $host ): string {
		$parts     = parse_url( $url );
		$authority = ( str_contains( $host, ':' ) ? '[' . $host . ']' : $host ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

		return 'https://' . $authority . ( $parts['path'] ?? '' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/**
	 * Pins `$curl` to the checked address before it connects. When an option can't be set, the
	 * handle is pointed at an address nothing listens on and limited to connecting, so no request
	 * byte leaves. Where cURL offers a pre-request hook (PHP 8.4+), the connected address is
	 * checked again there, and a mismatch aborts before the request is sent. On older PHP without
	 * `CURLOPT_PREREQFUNCTION`, connection reuse is disabled so a pooled socket from an earlier
	 * call with a different host/IP policy is never reused without verifying its peer IP.
	 *
	 * @param null|callable(\CurlHandle, int, mixed): bool $setopt     `curl_setopt` unless a test replaces it.
	 * @param null|bool                                    $has_prereq Override `defined( 'CURLOPT_PREREQFUNCTION' )` in tests.
	 */
	public static function pin( \CurlHandle $curl, string $host, int $port, string $address, ?callable $setopt = null, ?bool $has_prereq = null ): bool {
		$setopt     ??= curl_setopt( ... );
		$has_prereq ??= defined( 'CURLOPT_PREREQFUNCTION' );
		$ip           = str_contains( $address, ':' ) ? '[' . $address . ']' : $address;
		$pinned       = $setopt( $curl, CURLOPT_RESOLVE, array( "$host:$port:$ip" ) )
			&& $setopt( $curl, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS );
		if ( $pinned ) {
			if ( $has_prereq && defined( 'CURLOPT_PREREQFUNCTION' ) ) {
				$pinned = $setopt( $curl, CURLOPT_PREREQFUNCTION, static fn ( $h, string $connected ): int => self::same_address( $connected, $address ) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT );
			} else {
				$pinned = $setopt( $curl, CURLOPT_FRESH_CONNECT, true )
					&& $setopt( $curl, CURLOPT_FORBID_REUSE, true );
			}
		}
		if ( ! $pinned ) {
			curl_setopt( $curl, CURLOPT_URL, 'https://0.0.0.0:0/' );
			curl_setopt( $curl, CURLOPT_CONNECT_ONLY, true );
		}

		return $pinned;
	}

	private static function same_address( string $a, string $b ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Handle invalid addresses via the false return value.
		$a = @inet_pton( trim( $a, '[]' ) );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Handle invalid addresses via the false return value.
		$b = @inet_pton( trim( $b, '[]' ) );

		return false !== $a && $a === $b;
	}

	/** @return array{string, int} lowercase host and effective port of an https URL */
	private static function origin( string $url ): array {
		$parts = parse_url( $url );

		return array( self::host( (string) ( $parts['host'] ?? '' ) ), (int) ( $parts['port'] ?? 443 ) );
	}

	/**
	 * The one spelling of a URL's host that the policy, the pin and the redirect origin check all
	 * use: lowercase, brackets off, and a trailing root dot dropped (`Example.COM.` is
	 * `example.com`). A name with an empty label (`.a.com`, `a..com`) normalizes to '' and is refused.
	 */
	private static function host( string $host ): string {
		$host = strtolower( rtrim( trim( $host, "[] \t\n\r\0\x0B" ), '.' ) );

		return str_starts_with( $host, '.' ) || str_contains( $host, '..' ) ? '' : $host;
	}

	/** A Location header resolved against the request URL as RFC 3986 §5.2 does; fragments drop. */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Keep the existing public method signature.
	public static function resolveUrl( string $base, string $location ): string {
		$location = (string) preg_replace( '/#.*\z/s', '', $location );
		if ( preg_match( '#\A[a-z][a-z0-9+.-]*:#i', $location ) === 1 ) {
			return $location;
		}
		$b          = parse_url( $base );
		$authority  = $b['host'] . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );
		$base_path  = $b['path'] ?? '/';
		$base_query = isset( $b['query'] ) ? '?' . $b['query'] : '';
		if ( str_starts_with( $location, '//' ) ) {
			return 'https:' . $location;
		}
		[$path, $query] = array_pad( explode( '?', $location, 2 ), 2, null );
		$query          = null === $query ? '' : '?' . $query;
		if ( '' === $path ) {
			// `?page=2` keeps the whole base path; an empty reference keeps the base query too.
			return 'https://' . $authority . $base_path . ( '' !== $query ? $query : $base_query );
		}
		$merged = str_starts_with( $path, '/' ) ? $path : preg_replace( '#/[^/]*\z#', '/', $base_path ) . $path;

		return 'https://' . $authority . self::remove_dots( $merged ) . $query;
	}

	/** RFC 3986 §5.2.4: drop `.` segments and fold `..` into their parent. */
	private static function remove_dots( string $path ): string {
		$out      = array();
		$segments = explode( '/', $path );
		foreach ( $segments as $i => $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				if ( '..' === $segment && count( $out ) > 1 ) {
					array_pop( $out );
				}
				if ( count( $segments ) - 1 === $i ) {
					$out[] = '';
				}
				continue;
			}
			$out[] = $segment;
		}
		$result = implode( '/', $out );

		return str_starts_with( $result, '/' ) ? $result : '/' . $result;
	}

	private static function refuse( string $code, string $message ): JsError {
		return JsError::host( 502, $code, $message, 'TypeError' );
	}
}
