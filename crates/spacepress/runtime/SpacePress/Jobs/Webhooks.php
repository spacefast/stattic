<?php

declare(strict_types=1);

namespace SpacePress\Jobs;

use SpacePress\Env;
use SpacePress\Extensions;
use SpacePress\HttpError;
use SpacePress\Http;
use SpacePress\Js;
use SpacePress\Viewer;

use function SpacePress\db;

/**
 * Webhooks (§6.1, D2). Outbound: every committed pipeline write on a collection a webhook listens
 * to enqueues the built-in `spacepress.webhook` job, which POSTs a signed JSON event and retries on
 * failure with the job backoff. Inbound: an action or route handler with `signature` verifies an
 * HMAC over the raw body instead of an access rule.
 */
final class Webhooks {

	public const JOB         = 'spacepress.webhook';
	public const RETRIES     = 8;
	public const TOLERANCE_S = 300;
	private const EVENTS     = array(
		'create' => 'created',
		'update' => 'updated',
		'delete' => 'deleted',
	);

	public static function register(): void {
		Extensions::onWritten( self::written( ... ) );
		Extensions::beforeAction( self::verify( ... ) );
	}

	public static function spec(): array {
		$json = array( 'type' => 'json' );

		return array(
			'input'   => array(
				'webhook'    => array(
					'type'    => 'integer',
					'notNull' => true,
				),
				'event'      => array(
					'type'    => 'text',
					'notNull' => true,
				),
				'collection' => array(
					'type'    => 'text',
					'notNull' => true,
				),
				'id'         => $json,
				'row'        => $json,
				'previous'   => $json,
			),
			'handler' => self::deliver( ... ),
			'retries' => self::RETRIES,
			'agents'  => false,
		);
	}

	/**
	 * Extensions::onWritten: inside the write's transaction, so a rollback drops the event too. A
	 * preview's seed queues nothing ({@see \SpacePress\Preview::quiet()}).
	 */
	public static function written( string $op, string $collection, array $row, ?array $previous ): void {
		if ( \SpacePress\Preview::quiet() ) {
			return;
		}
		$db    = db();
		$event = $collection . '.' . self::EVENTS[ $op ];
		$pk    = $db->schema()->collection( $collection )['primaryKey'];
		foreach ( $db->schema()->webhooks() as $i => $hook ) {
			if ( ! in_array( $event, $hook['events'], true ) && ! in_array( '*', $hook['events'], true ) ) {
				continue;
			}
			$input = array(
				'webhook'    => $i,
				'event'      => $event,
				'collection' => $collection,
				'id'         => $row[ $pk ] ?? null,
				'row'        => $row,
			);
			if ( 'update' === $op ) {
				$input['previous'] = $previous;
			}
			Jobs::enqueue( self::JOB, $input );
		}
	}

	/** The job handler: one delivery attempt; any non-2xx throws so the runner backs off and retries. */
	public static function deliver( array $input, array $ctx ): void {
		$hook   = db()->schema()->webhooks()[ $input['webhook'] ] ?? throw new \RuntimeException( "webhook {$input['webhook']} is no longer configured" );
		$url    = Env::resolve( $hook['url'] );
		$secret = Env::resolve( $hook['secret'] );
		if ( null === $url || '' === $url || null === $secret || '' === $secret ) {
			throw new \RuntimeException( 'webhook url or secret is not set in the environment' );
		}
		$data = array( 'row' => $input['row'] );
		if ( array_key_exists( 'previous', $input ) && null !== $input['previous'] ) {
			$data['previous'] = $input['previous'];
		}
		$body    = Js::jsonStringify(
			array(
				'id'         => $ctx['jobId'],
				'event'      => $input['event'],
				'collection' => $input['collection'],
				'at'         => Js::iso( Js::now() ),
				'data'       => $data,
			)
		) ?? '{}';
		$t       = intdiv( Js::now(), 1000 );
		$headers = array(
			'Content-Type'         => 'application/json',
			'SpacePress-Event-Id'  => $ctx['jobId'],
			'SpacePress-Event'     => $input['event'],
			'SpacePress-Signature' => 't=' . $t . ',v1=' . self::sign( $secret, $t . '.' . $body ),
		);
		if ( isset( $hook['bearerToken'] ) ) {
			if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
				throw new \RuntimeException( 'webhook bearer authentication requires an HTTPS URL' );
			}
			$token = Env::resolve( $hook['bearerToken'] );
			// RFC 6750 section 2.1: b64token. Reject a missing or invalid binding before delivery.
			if ( null === $token || 1 !== preg_match( '#^[A-Za-z0-9._~+/-]+=*$#D', $token ) ) {
				throw new \RuntimeException( 'webhook bearer token is missing or invalid' );
			}
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		$response = Http::post( $url, $body, $headers );
		if ( $response['status'] < 200 || $response['status'] > 299 ) {
			throw new \RuntimeException( "webhook endpoint answered {$response['status']}" );
		}
	}

	/** Extensions::beforeAction: `signature` replaces the access check; the verified caller is anonymous. */
	public static function verify( array $spec, string $name, string $rawBody, array $headers, ?Viewer $viewer ): void { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$signature = $spec['signature'] ?? null;
		if ( null === $signature || null === $viewer ) {
			return; // no signature option, or the trusted CLI
		}
		$secret = Env::resolve( $signature['secret'] );
		$given  = $headers[ strtolower( $signature['header'] ) ] ?? null;
		if ( null === $secret || '' === $secret ) {
			error_log( "[spacepress] action $name: signature secret {$signature['secret']['env']} is not set" );
			throw self::invalid();
		}
		if ( ! is_string( $given ) || ! match ( $signature['scheme'] ) {
			'spacepress' => self::verify_zero( $secret, $given, $rawBody ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			'hmac-sha256' => self::verify_hmac( $secret, $given, $rawBody ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
			default => false,
		}) {
			throw self::invalid();
		}
	}

	/**
	 * HMAC-SHA256 of the raw body, as providers send it: hex (GitHub, with or without `sha256=`) or
	 * base64 (WooCommerce, Shopify). Either is decoded to the 32 digest bytes and compared in
	 * constant time with the expected digest.
	 */
	private static function verify_hmac( string $secret, string $header, string $rawBody ): bool { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$given = trim( $header );
		if ( strncasecmp( $given, 'sha256=', 7 ) === 0 ) {
			$given = substr( $given, 7 );
		}
		$digest = match ( true ) {
			preg_match( '/^[0-9a-f]{64}$/iD', $given ) === 1 => hex2bin( $given ),
			preg_match( '#^[A-Za-z0-9+/]{43}=?$#D', $given ) === 1 => base64_decode( $given, true ),
			default => false,
		};

		return is_string( $digest ) && hash_equals( hash_hmac( 'sha256', $rawBody, $secret, true ), $digest ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
	}

	/** `t=<unix>,v1=<hex>[,v1=<hex>]`: fresh timestamp and any matching v1 (secret rotation). */
	private static function verify_zero( string $secret, string $header, string $rawBody ): bool { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		$t          = null;
		$candidates = array();
		foreach ( explode( ',', $header ) as $part ) {
			[$k, $v] = array_pad( explode( '=', trim( $part ), 2 ), 2, '' );
			if ( 't' === $k && preg_match( '/^\d{1,12}$/D', $v ) ) {
				$t = (int) $v;
			} elseif ( 'v1' === $k ) {
				$candidates[] = strtolower( $v );
			}
		}
		if ( null === $t || abs( intdiv( Js::now(), 1000 ) - $t ) > self::TOLERANCE_S ) {
			return false;
		}
		$expected = self::sign( $secret, $t . '.' . $rawBody ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		foreach ( $candidates as $candidate ) {
			if ( hash_equals( $expected, $candidate ) ) {
				return true;
			}
		}

		return false;
	}

	public static function sign( string $secret, string $payload ): string {
		return hash_hmac( 'sha256', $payload, $secret );
	}

	private static function invalid(): HttpError {
		return new HttpError( 401, 'invalid_signature', 'The request signature is missing, stale or invalid' );
	}
}
