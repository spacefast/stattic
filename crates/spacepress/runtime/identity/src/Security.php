<?php

declare(strict_types=1);

namespace SpacePress\Identity;

final class Security {

	public function __construct( private DB $db ) {}
	public static function token( int $bytes = 32 ): string {
		return rtrim(
			strtr( base64_encode( random_bytes( $bytes ) ), '+/', '-_' ),
			'=',
		);
	}
	public static function hash( string $value ): string {
		return wp_hash( $value, 'auth', 'sha256' );
	}
	private const WRAP_PREFIX = 'v1:';

	/**
	 * Encrypt a secret. Pass `$versioned = true` for signing keys wrapped under the rotatable
	 * `SP_IDENTITY_MASTER_KEY` ring (migrated via `Keys::resealAll()`); other secrets (MFA TOTP
	 * seeds, webhook secrets) stay on the WordPress salt so retiring a master key never invalidates
	 * enrolled authenticators or webhooks.
	 */
	public static function seal( string $value, bool $versioned = false ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ring  = $versioned ? self::masterKeys() : array();
		if ( array() !== $ring ) {
			$kid = (string) array_key_first( $ring );
			return self::WRAP_PREFIX . $kid . ':' . base64_encode(
				$nonce .
					sodium_crypto_secretbox(
						$value,
						$nonce,
						$ring[ $kid ],
					),
			);
		}
		return base64_encode(
			$nonce .
				sodium_crypto_secretbox(
					$value,
					$nonce,
					hash( 'sha256', wp_salt( 'secure_auth' ), true ),
				),
		);
	}
	public static function open( string $value, ?bool &$needsReseal = null ): string { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve readable parameter name.
		$needsReseal = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve readable parameter name.
		$ring        = self::masterKeys();
		$activeKid   = array() !== $ring ? (string) array_key_first( $ring ) : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve readable variable name.
		if ( str_starts_with( $value, self::WRAP_PREFIX ) ) {
			$parts = explode( ':', $value, 3 );
			if ( 3 !== count( $parts ) || '' === $parts[1] || '' === $parts[2] ) {
				throw new Failure( 'invalid_secret', 'Secret unavailable.', 500 );
			}
			$raw = base64_decode( $parts[2], true );
			if ( false === $raw || strlen( $raw ) < 40 ) {
				throw new Failure( 'invalid_secret', 'Secret unavailable.', 500 );
			}
			$nonce  = substr( $raw, 0, 24 );
			$cipher = substr( $raw, 24 );
			$order  = array();
			if ( isset( $ring[ $parts[1] ] ) ) {
				$order[ $parts[1] ] = $ring[ $parts[1] ];
			}
			foreach ( $ring as $kid => $key ) {
				if ( ! isset( $order[ $kid ] ) ) {
					$order[ $kid ] = $key;
				}
			}
			foreach ( $order as $kid => $key ) {
				$plain = sodium_crypto_secretbox_open( $cipher, $nonce, $key );
				if ( false !== $plain ) {
					$needsReseal = (string) $kid !== $activeKid || $parts[1] !== $activeKid; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve readable variable name.
					return $plain;
				}
			}
			throw new Failure( 'invalid_secret', 'Secret unavailable.', 500 );
		}
		$raw = base64_decode( $value, true );
		if ( false === $raw || strlen( $raw ) < 40 ) {
			throw new Failure( 'invalid_secret', 'Secret unavailable.', 500 );
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, 24 ),
			substr( $raw, 0, 24 ),
			hash( 'sha256', wp_salt( 'secure_auth' ), true ),
		);
		if ( false === $plain ) {
			throw new Failure( 'invalid_secret', 'Secret unavailable.', 500 );
		}
		// Legacy salt-wrapped secret: mark for lazy re-seal whenever a dedicated master key is configured.
		$needsReseal = null !== $activeKid; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve readable variable name.
		return $plain;
	}

	/**
	 * Dedicated versioned wrapping key ring (`SP_IDENTITY_MASTER_KEY`, optionally extended with
	 * `SP_IDENTITY_MASTER_KEYS`). The first key is active for sealing; all entries are tried for
	 * decryption. Returns an empty array when no dedicated master key is configured.
	 *
	 * @return array<string, string> key id => 32-byte raw secretbox key
	 */
	public static function masterKeys(): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP naming conventions.
		$raw = self::env( 'SP_IDENTITY_MASTER_KEY' );
		if ( function_exists( 'apply_filters' ) ) {
			$raw = apply_filters( 'sp_identity_master_key', $raw );
		}
		$ring  = self::parse_key_ring( $raw );
		$extra = self::env( 'SP_IDENTITY_MASTER_KEYS' );
		if ( '' !== $extra ) {
			foreach ( self::parse_key_ring( $extra ) as $kid => $key ) {
				if ( ! isset( $ring[ $kid ] ) ) {
					$ring[ $kid ] = $key;
				}
			}
		}
		return $ring;
	}

	/** @return array<string, string> */
	private static function parse_key_ring( mixed $raw ): array {
		$items = array();
		if ( is_array( $raw ) ) {
			$items = $raw;
		} elseif ( is_string( $raw ) ) {
			$trimmed = trim( $raw );
			if ( '' === $trimmed ) {
				return array();
			}
			if ( str_starts_with( $trimmed, '{' ) || str_starts_with( $trimmed, '[' ) ) {
				$decoded = json_decode( $trimmed, true );
				if ( is_array( $decoded ) ) {
					$items = $decoded;
				} else {
					$items = array( $trimmed );
				}
			} else {
				$items = array_filter( array_map( 'trim', explode( ',', $trimmed ) ), static fn ( string $s ): bool => '' !== $s );
			}
		} else {
			return array();
		}
		$ring = array();
		foreach ( $items as $k => $v ) {
			if ( ! is_string( $v ) ) {
				continue;
			}
			$v = trim( $v );
			if ( '' === $v ) {
				continue;
			}
			if ( is_string( $k ) && preg_match( '/^[A-Za-z0-9_-]{1,32}$/', $k ) ) {
				$kid      = $k;
				$material = $v;
			} elseif ( str_contains( $v, ':' ) ) {
				[$prefix, $rest] = explode( ':', $v, 2 );
				if ( '' !== $rest && preg_match( '/^[A-Za-z0-9_-]{1,32}$/', $prefix ) ) {
					$kid      = $prefix;
					$material = $rest;
				} else {
					$kid      = substr( hash( 'sha256', 'sp-identity-kid:' . $v ), 0, 12 );
					$material = $v;
				}
			} else {
				$kid      = substr( hash( 'sha256', 'sp-identity-kid:' . $v ), 0, 12 );
				$material = $v;
			}
			if ( ! isset( $ring[ $kid ] ) ) {
				$ring[ $kid ] = hash( 'sha256', 'sp-identity-wrap:' . $material, true );
			}
		}
		return $ring;
	}

	/**
	 * Client IP for rate limiting: uses `REMOTE_ADDR` directly unless it matches `SP_TRUSTED_PROXIES`,
	 * in which case ONLY the single authoritative proxy header configured via
	 * `SP_TRUSTED_PROXY_HEADER` (default `X-Forwarded-For`, walked right-to-left skipping trusted
	 * hops) is consulted. Non-authoritative headers (`CF-Connecting-IP`, `True-Client-IP`, `X-Real-IP`)
	 * are never accepted unless explicitly selected as `SP_TRUSTED_PROXY_HEADER`, preventing header
	 * confusion spoofing behind proxies that pass unrelated headers through unchanged.
	 */
	public static function clientIp(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP naming conventions.
		$remote = trim( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		if ( '' === $remote ) {
			return '';
		}
		$proxies = self::trusted_proxies();
		if ( array() === $proxies || ! self::ip_in_list( $remote, $proxies ) ) {
			return $remote;
		}
		$header = self::trusted_proxy_header();
		if ( 'HTTP_X_FORWARDED_FOR' === $header ) {
			$xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
			if ( is_string( $xff ) && '' !== trim( $xff ) ) {
				$hops = array_reverse( array_map( 'trim', explode( ',', $xff ) ) );
				foreach ( $hops as $hop ) {
					$bin = '' !== $hop ? @inet_pton( $hop ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- inet_pton warns on malformed IPs.
					if ( false === $bin ) {
						// Stop at malformed entries instead of walking left into untrusted client input.
						break;
					}
					$canonical = inet_ntop( $bin );
					if ( false !== $canonical && ! self::ip_in_list( $canonical, $proxies ) ) {
						return $canonical;
					}
				}
			}
			return $remote;
		}
		$candidate = trim( (string) ( $_SERVER[ $header ] ?? '' ) );
		$bin       = '' !== $candidate ? @inet_pton( $candidate ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- inet_pton warns on malformed IPs.
		if ( false !== $bin ) {
			$canonical = inet_ntop( $bin );
			if ( false !== $canonical && ! self::ip_in_list( $canonical, $proxies ) ) {
				return $canonical;
			}
		}
		return $remote;
	}

	private static function trusted_proxy_header(): string {
		$raw = self::env( 'SP_TRUSTED_PROXY_HEADER' );
		if ( function_exists( 'apply_filters' ) ) {
			$raw = apply_filters( 'sp_identity_trusted_proxy_header', $raw );
		}
		$normalized = is_string( $raw ) ? strtoupper( str_replace( '-', '_', trim( $raw ) ) ) : '';
		if ( '' !== $normalized && ! str_starts_with( $normalized, 'HTTP_' ) ) {
			$normalized = 'HTTP_' . $normalized;
		}
		return match ( $normalized ) {
			'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' => $normalized,
			default => 'HTTP_X_FORWARDED_FOR',
		};
	}

	/** @return list<string> */
	private static function trusted_proxies(): array {
		$raw = self::env( 'SP_TRUSTED_PROXIES' );
		if ( function_exists( 'apply_filters' ) ) {
			$raw = apply_filters( 'sp_identity_trusted_proxies', $raw );
		}
		if ( is_array( $raw ) ) {
			$parts = $raw;
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$parts = preg_split( '/[\s,]+/', trim( $raw ) ) ?: array(); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Keep falsey fallback.
		} else {
			return array();
		}
		return array_values( array_filter( array_map( static fn ( mixed $v ): string => is_string( $v ) ? trim( $v ) : '', $parts ), static fn ( string $s ): bool => '' !== $s ) );
	}

	/** @param list<string> $entries */
	private static function ip_in_list( string $ip, array $entries ): bool {
		foreach ( $entries as $entry ) {
			if ( self::ip_matches( $ip, $entry ) ) {
				return true;
			}
		}
		return false;
	}

	private static function ip_matches( string $ip, string $cidr ): bool {
		$ipBin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- inet_pton warns on malformed IPs.
		if ( false === $ipBin ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
			return false;
		}
		if ( ! str_contains( $cidr, '/' ) ) {
			$entryBin = @inet_pton( $cidr ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- inet_pton warns on malformed IPs.
			return false !== $entryBin && $ipBin === $entryBin; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
		}
		[$subnet, $bitsStr] = explode( '/', $cidr, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
		$subnetBin          = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- inet_pton warns on malformed IPs.
		if ( false === $subnetBin || strlen( $subnetBin ) !== strlen( $ipBin ) || ! ctype_digit( $bitsStr ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
			return false;
		}
		$maxBits = strlen( $ipBin ) * 8; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
		$bits    = (int) $bitsStr; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
		if ( $bits < 0 || $bits > $maxBits ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
			return false;
		}
		$fullBytes = intdiv( $bits, 8 ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
		$remBits   = $bits % 8; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
		if ( $fullBytes > 0 && substr( $ipBin, 0, $fullBytes ) !== substr( $subnetBin, 0, $fullBytes ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
			return false;
		}
		if ( $remBits > 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
			$mask = ( 0xFF << ( 8 - $remBits ) ) & 0xFF; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
			if ( ( ord( $ipBin[ $fullBytes ] ) & $mask ) !== ( ord( $subnetBin[ $fullBytes ] ) & $mask ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve variable name.
				return false;
			}
		}
		return true;
	}

	private static function env( string $name ): string {
		if ( class_exists( \SpacePress\Env::class ) ) {
			return trim( (string) ( \SpacePress\Env::get( $name ) ?? '' ) );
		}
		$value = null;
		if ( defined( $name ) && is_scalar( constant( $name ) ) ) {
			$value = (string) constant( $name );
		}
		if ( null === $value ) {
			$env   = getenv( $name );
			$value = false === $env ? '' : $env;
		}
		return trim( $value );
	}
	public function event( int $uid, string $type, array $detail = array() ): void {
		$id = $this->db->insert(
			'events',
			array(
				'wp_user_id' => $uid,
				'type'       => $type,
				'detail'     => wp_json_encode( $detail ),
				'created_at' => time(),
			)
		);
		foreach ( get_option( 'sp_identity_webhooks', array() ) as $endpoint ) {
			$this->db->insert(
				'deliveries',
				array(
					'event_id'    => $id,
					'endpoint_id' => $endpoint['id'],
					'next_at'     => time(),
				)
			);
		}
		do_action( 'sp_identity_session_event', $type, $uid, $id );
	}
	/** @var (\Closure(): int)|null the limiter's clock, for tests; null is `time()` */
	public static ?\Closure $clock = null;
	private static function now(): int {
		return null === self::$clock ? time() : ( self::$clock )();
	}
	/**
	 * Count one attempt in a bucket, and refuse it when the bucket holds more than $max.
	 *
	 * A bucket is one row, and its window starts at the first attempt: `expires_at` is set then and
	 * stays until it has passed, when the next attempt starts a new window from one. So a bucket
	 * allows $max attempts per window in the long run, and its windows don't line up with the clock
	 * or with other buckets'. It is still a counter per window, not a count over every span of
	 * $window seconds: one attempt, then $max - 1 as that window ends and $max as the next begins,
	 * is 2 * $max - 1 allowed close together.
	 *
	 * The write is one statement, so two requests at once both count. Both assignments read the
	 * stored `expires_at`: MariaDB and MySQL apply them left to right, so `hits` comes first; SQLite
	 * reads the stored row for every expression. The count is read back in the same transaction,
	 * which holds the row until then: without it, another request restarting the window between the
	 * write and the read would hand this one the new window's count. The refusal is thrown after the
	 * commit, so a refused attempt stays counted.
	 *
	 * Rows from before windows started at the first attempt have other ids and expire unread
	 * ({@see Maintenance::run()} deletes them).
	 */
	public function limit(
		string $bucket,
		int $max = 10,
		int $window = 300,
	): void {
		$id   = self::hash( $bucket );
		$now  = self::now();
		$hits = $this->db->transaction(
			function () use ( $id, $now, $window ): int {
				$this->db->run(
					"INSERT INTO {$this->db->prefix}limits (id,hits,expires_at) VALUES (%s,1,%d) ON DUPLICATE KEY UPDATE hits=IF(expires_at<%d,1,hits+1), expires_at=IF(expires_at<%d,%d,expires_at)",
					$id,
					$now + $window,
					$now,
					$now,
					$now + $window,
				);
				$row = $this->db->row(
					"SELECT hits FROM {$this->db->prefix}limits WHERE id=%s",
					$id,
				);
				return (int) $row['hits'];
			}
		);
		if ( $hits > $max ) {
			throw new Failure(
				'rate_limited',
				'Too many attempts. Try again later.',
				429,
			);
		}
	}
	/**
	 * Whether a bucket has reached $max in its current window. Counts nothing ({@see limit()} and
	 * {@see reserve()} do); a window that has ended holds nothing.
	 */
	public function limited( string $bucket, int $max = 10 ): bool {
		$row = $this->db->row(
			"SELECT hits FROM {$this->db->prefix}limits WHERE id=%s AND expires_at>=%d",
			self::hash( $bucket ),
			self::now(),
		);
		return null !== $row && (int) $row['hits'] >= $max;
	}
	/**
	 * Atomically reserve one attempt slot in a bucket up to $max for $window seconds.
	 * Prevents concurrent login bursts from racing past $max before password verification finishes.
	 * Callers that only want failed attempts counted call {@see release()} on success, passing the
	 * returned `expires_at` window identifier so a late release cannot decrement a newer window.
	 *
	 * @return array{allowed: bool, created: bool, prev_expires_at: ?int, expires_at: ?int}
	 */
	public function reserve( string $bucket, int $max = 10, int $window = 300 ): array {
		$id  = self::hash( $bucket );
		$now = self::now();
		return $this->db->transaction(
			function () use ( $id, $now, $max, $window ): array {
				$row = $this->db->row(
					"SELECT hits, expires_at FROM {$this->db->prefix}limits WHERE id=%s FOR UPDATE",
					$id,
				);
				if ( null !== $row ) {
					$expires = (int) $row['expires_at'];
					if ( $expires < $now ) {
						$new_expires = $now + $window;
						$this->db->run(
							"UPDATE {$this->db->prefix}limits SET hits=1, expires_at=%d WHERE id=%s",
							$new_expires,
							$id,
						);
						return array(
							'allowed'         => true,
							'created'         => false,
							'prev_expires_at' => $expires,
							'expires_at'      => $new_expires,
						);
					}
					if ( (int) $row['hits'] >= $max ) {
						return array(
							'allowed'         => false,
							'created'         => false,
							'prev_expires_at' => null,
							'expires_at'      => null,
						);
					}
					$this->db->run(
						"UPDATE {$this->db->prefix}limits SET hits=hits+1 WHERE id=%s",
						$id,
					);
					return array(
						'allowed'         => true,
						'created'         => false,
						'prev_expires_at' => null,
						'expires_at'      => $expires,
					);
				}
				// Row did not exist: upsert handles a concurrent first inserter atomically.
				$this->db->run(
					"INSERT INTO {$this->db->prefix}limits (id,hits,expires_at) VALUES (%s,1,%d) ON DUPLICATE KEY UPDATE hits=IF(expires_at<%d,1,hits+1), expires_at=IF(expires_at<%d,%d,expires_at)",
					$id,
					$now + $window,
					$now,
					$now,
					$now + $window,
				);
				$after = $this->db->row(
					"SELECT hits, expires_at FROM {$this->db->prefix}limits WHERE id=%s",
					$id,
				);
				$hits  = (int) ( $after['hits'] ?? 1 );
				if ( $hits > $max ) {
					$this->db->run(
						"UPDATE {$this->db->prefix}limits SET hits=%d WHERE id=%s AND hits>%d",
						$max,
						$id,
						$max,
					);
					return array(
						'allowed'         => false,
						'created'         => false,
						'prev_expires_at' => null,
						'expires_at'      => null,
					);
				}
				return array(
					'allowed'         => true,
					'created'         => 1 === $hits,
					'prev_expires_at' => null,
					'expires_at'      => (int) ( $after['expires_at'] ?? ( $now + $window ) ),
				);
			}
		);
	}
	/**
	 * Release a previously reserved slot (e.g. when authentication succeeded or failed for a
	 * non-password reason). Restores the row state cleanly only if the row still belongs to the
	 * same active window (`$expires_at`), so a late release never erases failures in a newer window.
	 */
	public function release( string $bucket, bool $created = false, ?int $prev_expires_at = null, ?int $expires_at = null ): void {
		$id  = self::hash( $bucket );
		$now = self::now();
		$this->db->transaction(
			function () use ( $id, $created, $prev_expires_at, $expires_at, $now ): void {
				$row = $this->db->row(
					"SELECT hits, expires_at FROM {$this->db->prefix}limits WHERE id=%s FOR UPDATE",
					$id,
				);
				if ( null === $row ) {
					return;
				}
				$row_expires = (int) $row['expires_at'];
				if ( ( null !== $expires_at && $row_expires !== $expires_at ) || $row_expires < $now ) {
					return;
				}
				$next = max( 0, (int) $row['hits'] - 1 );
				if ( 0 === $next && $created ) {
					$this->db->run(
						"DELETE FROM {$this->db->prefix}limits WHERE id=%s",
						$id,
					);
				} elseif ( 0 === $next && null !== $prev_expires_at ) {
					$this->db->run(
						"UPDATE {$this->db->prefix}limits SET hits=0, expires_at=%d WHERE id=%s",
						$prev_expires_at,
						$id,
					);
				} else {
					$this->db->run(
						"UPDATE {$this->db->prefix}limits SET hits=%d WHERE id=%s",
						$next,
						$id,
					);
				}
			}
		);
	}
	public function challenge(
		string $purpose,
		int $uid,
		string $session,
		array $payload,
		string $secret,
		int $ttl = 300,
	): string {
		$id = bin2hex( random_bytes( 16 ) );
		$this->db->insert(
			'challenges',
			array(
				'id'          => $id,
				'purpose'     => $purpose,
				'wp_user_id'  => $uid,
				'session_id'  => $session,
				'secret_hash' => self::hash( $secret ),
				'payload'     => wp_json_encode( $payload ),
				'expires_at'  => time() + $ttl,
			)
		);
		return $id;
	}
	public function consume(
		string $id,
		string $purpose,
		string $secret,
		?string $session = null,
	): array {
		$result = $this->db->transaction(
			function () use (
				$id,
				$purpose,
				$secret,
				$session,
			) {
				$row = $this->db->row(
					"SELECT * FROM {$this->db->prefix}challenges WHERE id=%s FOR UPDATE",
					$id,
				);
				if (
				! $row ||
				$row['purpose'] !== $purpose ||
				null !== $row['consumed_at'] ||
				(int) $row['expires_at'] <= time() ||
				(int) $row['attempts'] >= 5 ||
				( null !== $session &&
					! hash_equals( $row['session_id'], $session ) )
				) {
					return null;
				}
				$this->db->run(
					"UPDATE {$this->db->prefix}challenges SET attempts=attempts+1 WHERE id=%s",
					$id,
				);
				if ( ! hash_equals( $row['secret_hash'], self::hash( $secret ) ) ) {
					return null;
				}
				$this->db->run(
					"UPDATE {$this->db->prefix}challenges SET consumed_at=%d WHERE id=%s",
					time(),
					$id,
				);
				$row['payload'] = json_decode(
					$row['payload'],
					true,
					32,
					JSON_THROW_ON_ERROR,
				);
				return $row;
			}
		);
		if ( ! $result ) {
			throw new Failure(
				'invalid_challenge',
				'The code is incorrect, used, or expired.',
			);
		}
		return $result;
	}
	public function mail(
		string $email,
		string $code,
		string $purpose,
		int $uid,
	): void {
		$ok = wp_mail(
			$email,
			/* translators: %s: Site name. */
			sprintf( __( 'Your %s code', 'spacepress-identity' ), get_bloginfo( 'name' ) ),
			sprintf(
				"Your code is %s.\n\nIt expires in five minutes. Request: %s.\nIf you did not request it, ignore this message.",
				$code,
				$purpose,
			),
		);
		$this->event(
			$uid,
			$ok ? 'email.accepted' : 'email.failed',
			array(
				'purpose' => $purpose,
			)
		);
		if ( ! $ok ) {
			throw new Failure(
				'email_delivery_failed',
				'Email could not be sent. Please try again later.',
				503,
			);
		}
	}
}
