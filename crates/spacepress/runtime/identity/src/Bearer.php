<?php

declare(strict_types=1);

namespace SpacePress\Identity;

/**
 * `Authorization: Bearer <access token>` on WordPress: a `determine_current_user` filter at
 * priority 20, after core's cookie and application-password resolvers, with the same checks as
 * UserInfo (signature, issuer, expiry, unrevoked jti and session, active account, enabled app).
 *
 * A presented token that does not resolve is an authentication error, not an anonymous request:
 * `rest_authentication_errors` answers 401 `invalid_token` (403 `suspended` when the signature is
 * ours but the account is suspended or deleted). A consumer that renders its own errors can take
 * the reason through `failure()` and opt out with the `sp_identity_bearer_error` filter.
 */
final class Bearer {

	private static ?string $failure = null;
	private static ?array $token    = null;

	public static function resolve( mixed $userId ): mixed { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		self::$token   = null;
		self::$failure = null;
		$raw           = self::header();
		// An application password (core, priority 20 before us) wins; a logged-in WordPress cookie
		// doesn't: REST discards a cookie user without a nonce, and an explicit Bearer is the
		// caller's chosen identity.
		if ( $userId && ( null === $raw || self::appPassword() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			return $userId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		}
		if ( null === $raw ) {
			return $userId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		}
		if ( '' === $raw ) {
			self::$failure = 'invalid_token';
			// Never fall back to a WordPress login cookie when an explicit Bearer header is malformed.
			return 0;
		}
		try {
			$token = ( new OAuth( Plugin::$db, Plugin::$accounts ) )->access( $raw );
			if ( null === $token ) {
				$claims        = Keys::verify( $raw, true );
				$status        = null !== $claims && is_string( $claims['sub'] ?? null ) && ctype_digit( $claims['sub'] )
					? Plugin::$accounts->status( (int) $claims['sub'] )
					: 'none';
				self::$failure = in_array( $status, array( 'suspended', 'deletion_requested', 'deleted' ), true ) ? 'suspended' : 'invalid_token';
				// Never fall back to a WordPress login cookie when an explicit Bearer failed.
				return 0;
			}
			self::$failure = null;
			self::$token   = $token;
			return $token['uid'];
		} catch ( Failure $e ) {
			self::$failure = $e->kind;
			return 0;
		}
	}

	private static function appPassword(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		return Plugin::applicationPassword() instanceof \WP_User;
	}

	/** rest_authentication_errors: a failed Bearer becomes an error unless a consumer handles it. */
	public static function errors( mixed $error ): mixed {
		if ( null !== self::$token ) {
			// Authenticated by its Bearer: answering `true` keeps core's cookie-nonce check
			// (priority 100) from logging out a request that also carried a WordPress cookie.
			return $error ?? true;
		}
		if ( null !== $error || null === self::$failure ) {
			return $error;
		}
		if ( 'storage_unavailable' === self::$failure ) {
			return new \WP_Error( 'storage_unavailable', 'Identity storage is unavailable. Please retry.', array( 'status' => 503 ) );
		}
		$suspended = 'suspended' === self::$failure;
		$wp_error  = new \WP_Error(
			self::$failure,
			$suspended ? 'This account is suspended.' : 'The access token is invalid, expired or revoked.',
			array( 'status' => $suspended ? 403 : 401 ),
		);
		return apply_filters( 'sp_identity_bearer_error', $wp_error, self::$failure );
	}

	/** Why the presented Bearer token failed this request: 'invalid_token', 'suspended' or null. */
	public static function failure(): ?string {
		return self::$failure;
	}

	/** The access token that authenticated this request (null for cookies/app passwords). */
	public static function token(): ?array {
		return self::$token;
	}

	/**
	 * Extract the presented Bearer token: null when no Bearer header was sent, '' when an explicit
	 * Bearer header is malformed, or the raw JWT string when syntactically valid.
	 */
	private static function header(): ?string {
		$header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
		if ( ! is_string( $header ) ) {
			return null;
		}
		$trimmed = trim( $header );
		if ( ! preg_match( '/^Bearer(?:\s+(.*))?$/iDs', $trimmed, $m ) ) {
			return null;
		}
		$token = trim( $m[1] ?? '' );
		return preg_match( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $token ) ? $token : '';
	}
}
