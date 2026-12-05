<?php

declare(strict_types=1);

namespace SpacePress\Identity;

use SpacePress\Identity\Vendor\Firebase\JWT\ExpiredException;
use SpacePress\Identity\Vendor\Firebase\JWT\JWT;
use SpacePress\Identity\Vendor\Firebase\JWT\Key;

/** RS256 signing keys: sealed private keys in an option, ten-minute overlap after rotation. */
final class Keys {

	private const OPTION = 'sp_identity_signing_keys';

	public static function rotate(): void {
		$resource = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		if ( false === $resource || ! openssl_pkey_export( $resource, $private ) ) {
			throw new Failure(
				'key_generation_failed',
				'Signing key generation failed.',
				500,
			);
		}
		$details   = openssl_pkey_get_details( $resource );
		$new_entry = array(
			'kid'     => bin2hex( random_bytes( 12 ) ),
			'private' => Security::seal( $private, true ),
			'public'  => $details['key'],
			'n'       => JWT::urlsafeB64Encode( $details['rsa']['n'] ),
			'e'       => JWT::urlsafeB64Encode( $details['rsa']['e'] ),
		);
		self::mutate(
			static function ( array $keys ) use ( $new_entry ): array {
				foreach ( $keys as &$key ) {
					if ( is_array( $key ) && ! isset( $key['retire_at'] ) ) {
						$key['retire_at'] = time() + 600;
					}
				}
				unset( $key );
				$keys = array_filter(
					$keys,
					static fn( mixed $k ): bool => is_array( $k ) && ( $k['retire_at'] ?? PHP_INT_MAX ) > time(),
				);
				array_unshift( $keys, $new_entry );
				return array( array_values( $keys ), null, true );
			},
			create: true,
		);
	}

	public static function current(): array {
		$keys = self::read();
		if ( ! $keys ) {
			self::rotate();
			$keys = self::read( true );
		}
		return $keys[0];
	}

	/** Sign claims with the current key; the header carries its kid. Lazily re-seals legacy/rotated keys. */
	public static function sign( array $claims ): string {
		$key     = self::current();
		$reseal  = false;
		$private = Security::open( $key['private'], $reseal );
		if ( $reseal ) {
			try {
				self::reseal( (string) $key['kid'], $private );
			} catch ( Failure ) {
				// Best-effort lazy re-seal: the private key is already decrypted for this signature.
			}
		}
		return JWT::encode(
			$claims,
			$private,
			'RS256',
			$key['kid'],
		);
	}

	/**
	 * Re-seal any stored signing keys still wrapped with a legacy salt or retired master key under
	 * the current active master key. Returns the number of keys re-sealed, or throws {@see Failure}
	 * if persistence fails so callers never confuse a write failure with zero keys needing reseal.
	 */
	public static function resealAll(): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP naming conventions.
		return (int) self::mutate(
			static function ( array $keys ): array {
				if ( array() === $keys ) {
					return array( $keys, 0, false );
				}
				$changed = 0;
				foreach ( $keys as &$entry ) {
					if ( ! is_array( $entry ) || ! is_string( $entry['private'] ?? null ) ) {
						continue;
					}
					$needs = false;
					$plain = Security::open( $entry['private'], $needs );
					if ( $needs ) {
						$entry['private'] = Security::seal( $plain, true );
						++$changed;
					}
				}
				unset( $entry );
				return array( array_values( $keys ), $changed, $changed > 0 );
			},
			create: false,
		);
	}

	private static function reseal( string $kid, string $private_key ): void {
		self::mutate(
			static function ( array $keys ) use ( $kid, $private_key ): array {
				if ( array() === $keys ) {
					return array( $keys, null, false );
				}
				$changed = false;
				foreach ( $keys as &$entry ) {
					if ( ! is_array( $entry ) || ! is_string( $entry['private'] ?? null ) ) {
						continue;
					}
					if ( ( $entry['kid'] ?? null ) === $kid ) {
						// Re-check under the lock so a concurrent reseal isn't overwritten redundantly.
						$still_needs = false;
						try {
							Security::open( $entry['private'], $still_needs );
						} catch ( Failure ) {
							$still_needs = true;
						}
						if ( $still_needs ) {
							$entry['private'] = Security::seal( $private_key, true );
							$changed          = true;
						}
					} else {
						try {
							$needs = false;
							$plain = Security::open( $entry['private'], $needs );
							if ( $needs ) {
								$entry['private'] = Security::seal( $plain, true );
								$changed          = true;
							}
						} catch ( Failure ) {
							// Keep other entries untouched if they can't be opened.
						}
					}
				}
				unset( $entry );
				return array( array_values( $keys ), null, $changed );
			},
			create: false,
		);
	}

	/**
	 * Atomically read, transform, and persist the signing-key option under a row lock so concurrent
	 * rotations and reseals never overwrite each other's writes. Writes go straight to `$wpdb->options`
	 * without publishing uncommitted state into WordPress's shared option cache; cache invalidation is
	 * deferred until the outermost transaction commits (and dropped on rollback).
	 *
	 * @param callable(array): array{0: array, 1: mixed, 2: bool} $fn
	 */
	private static function mutate( callable $fn, bool $create ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.fnFound -- Preserve naming style.
		if ( ! isset( Plugin::$db ) ) {
			$existing                = get_option( self::OPTION, array() );
			[$next, $result, $dirty] = $fn( is_array( $existing ) ? $existing : array() );
			if ( $dirty ) {
				wp_cache_delete( self::OPTION, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				if ( ! update_option( self::OPTION, array_values( $next ), false ) ) {
					throw new Failure(
						'key_persistence_failed',
						'Signing keys could not be saved.',
						500,
					);
				}
			}
			return $result;
		}
		return Plugin::$db->transaction(
			static function () use ( $fn, $create ): mixed {
				$wpdb = Plugin::$db->wp;
				$row  = Plugin::$db->row(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE",
					self::OPTION,
				);
				if ( null === $row && $create ) {
					$autoload = function_exists( 'wp_determine_option_autoload_value' ) ? 'off' : 'no';
					Plugin::$db->run(
						"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
						self::OPTION,
						maybe_serialize( array() ),
						$autoload,
					);
					$row = Plugin::$db->row(
						"SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE",
						self::OPTION,
					);
				}
				$keys                    = null !== $row ? maybe_unserialize( $row['option_value'] ) : array();
				[$next, $result, $dirty] = $fn( is_array( $keys ) ? $keys : array() );
				if ( $dirty ) {
					if ( null === $row ) {
						$autoload = function_exists( 'wp_determine_option_autoload_value' ) ? 'off' : 'no';
						Plugin::$db->run(
							"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
							self::OPTION,
							maybe_serialize( array() ),
							$autoload,
						);
					}
					$serialized = maybe_serialize( array_values( $next ) );
					$updated    = $wpdb->update(
						$wpdb->options,
						array( 'option_value' => $serialized ),
						array( 'option_name' => self::OPTION ),
						array( '%s' ),
						array( '%s' ),
					);
					if ( false === $updated ) {
						throw new Failure(
							'key_persistence_failed',
							'Signing keys could not be saved.',
							500,
						);
					}
					Plugin::$db->touchOption( self::OPTION );
				}
				return $result;
			}
		);
	}

	/**
	 * Verify an RS256 JWT issued here: a live key by kid, signature, exp/nbf/iat, and `iss`.
	 * Returns the claims, or null for anything else. `$expired` accepts an expired but otherwise
	 * valid token (RP-initiated logout's id_token_hint); the signature is checked before expiry.
	 */
	public static function verify( string $jwt, bool $expired = false ): ?array {
		$keys = array();
		foreach ( self::live() as $k ) {
			$keys[ $k['kid'] ] = new Key( $k['public'], 'RS256' );
		}
		try {
			$claims = (array) JWT::decode( $jwt, $keys );
		} catch ( ExpiredException $e ) {
			if ( ! $expired ) {
				return null;
			}
			$claims = (array) $e->getPayload();
		} catch ( \Throwable ) {
			return null;
		}
		return ( $claims['iss'] ?? null ) === OAuth::issuer() ? $claims : null;
	}

	public static function jwks(): array {
		self::current();
		return array(
			'keys' => array_map(
				fn( $k ) => array(
					'kty' => 'RSA',
					'use' => 'sig',
					'alg' => 'RS256',
					'kid' => $k['kid'],
					'n'   => $k['n'],
					'e'   => $k['e'],
				),
				self::live(),
			),
		);
	}

	/** @return list<array> */
	private static function read( bool $direct = false ): array {
		if ( isset( Plugin::$db ) && ( $direct || Plugin::$db->inTransaction() ) ) {
			$wpdb = Plugin::$db->wp;
			$row  = Plugin::$db->row(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",
				self::OPTION,
			);
			$keys = null !== $row ? maybe_unserialize( $row['option_value'] ) : array();
			return is_array( $keys ) ? array_values( $keys ) : array();
		}
		$keys = get_option( self::OPTION, array() );
		return is_array( $keys ) ? array_values( $keys ) : array();
	}

	/** @return list<array> */
	private static function live(): array {
		return array_values(
			array_filter(
				self::read(),
				fn( $k ) => ( $k['retire_at'] ?? PHP_INT_MAX ) > time(),
			),
		);
	}
}
