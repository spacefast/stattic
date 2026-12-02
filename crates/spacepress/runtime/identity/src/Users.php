<?php

declare(strict_types=1);

namespace SpacePress\Identity;

/**
 * Account administration on the site's one `wp_users` table: what a host's Abilities (Spacefast's
 * `spacefast/app-users-*`), the admin's Users screen and `wp spacepress identity` call to suspend,
 * restore and sign people out. Each call takes a WordPress user id and leaves the caller's own
 * permission check to the caller.
 *
 * A Space member the host projects into `wp_users` (`_spacefast_principal_kind` user meta) is a
 * WordPress user like any other here: suspending one ends its sessions on this site and refuses its
 * sign-ins until it is restored, while its membership stays the host's.
 */
final class Users {

	/** The user meta a host stamps on the rows it keeps for its own members. */
	public const MEMBER_META = '_spacefast_principal_kind';

	/** The account's status: `active`, `suspended`, `deletion_requested`, `deleted`, or `none` before identity first saw it. */
	public static function status( int $uid ): string {
		return Plugin::$accounts->status( $uid );
	}

	/**
	 * Suspends ($suspended true) or restores an account. Suspension revokes every identity and
	 * WordPress session the account holds. An account awaiting or completing deletion is not
	 * restored.
	 */
	public static function suspend( int $uid, bool $suspended ): string {
		if ( ! get_userdata( $uid ) ) {
			throw new Failure( 'account_unavailable', 'Account unavailable.', 404 );
		}
		if ( ! $suspended && in_array( self::status( $uid ), array( 'deletion_requested', 'deleted' ), true ) ) {
			throw new Failure( 'deletion_pending', 'An account awaiting or completing deletion cannot be restored.', 409 );
		}
		Plugin::$accounts->suspend( $uid, $suspended );
		return self::status( $uid );
	}

	/**
	 * Signs an account out: one identity session ($session), or all of them with every WordPress
	 * session too.
	 */
	public static function revoke( int $uid, ?string $session = null ): void {
		if ( ! get_userdata( $uid ) ) {
			throw new Failure( 'account_unavailable', 'Account unavailable.', 404 );
		}
		Plugin::$accounts->ensure( $uid );
		Plugin::$sessions->revoke( $uid, $session );
	}

	/**
	 * The account's identity sessions, newest first, without secrets.
	 *
	 * @return list<array{id: string, label: string, created_at: int, expires_at: int, revoked_at: int|null}>
	 */
	public static function sessions( int $uid ): array {
		return array_map(
			static fn ( array $row ): array => array(
				'id'         => (string) $row['id'],
				'label'      => (string) $row['label'],
				'created_at' => (int) $row['created_at'],
				'expires_at' => (int) $row['expires_at'],
				'revoked_at' => null === $row['revoked_at'] ? null : (int) $row['revoked_at'],
			),
			Plugin::$db->rows(
				'SELECT id,label,created_at,expires_at,revoked_at FROM ' . Plugin::$db->prefix . 'sessions WHERE wp_user_id=%d ORDER BY created_at DESC, id DESC LIMIT 100',
				$uid,
			)
		);
	}

	/** Whether a WordPress user is a row the host keeps for one of its members. */
	public static function member( int $uid ): bool {
		return $uid > 0 && '' !== (string) get_user_meta( $uid, self::MEMBER_META, true );
	}
}
