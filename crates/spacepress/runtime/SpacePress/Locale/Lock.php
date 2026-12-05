<?php

declare(strict_types=1);

namespace SpacePress\Locale;

use SpacePress\HttpError;
use SpacePress\Js;
use SpacePress\Wp\CompositeStore;

use function SpacePress\db;

/**
 * Concurrency for translation groups on MySQL (§7.3). InnoDB's REPEATABLE READ gives a request a
 * snapshot, so a value copied from a group, or the set of rows a change is propagated to, could be
 * stale by the time this request commits. Locking reads see the latest committed state and hold it:
 * when that differs from the request's snapshot, another request changed the group first and this
 * one fails with 409 `conflict` (retry) instead of committing a divergent group. The SQLite
 * translator serializes writers (one transaction at a time), so there the locking read is a plain one.
 */
final class Lock {

	/**
	 * The row as this request sees it must still be the latest committed version: compares a plain
	 * read (the request's snapshot) with a locking read of every place the row is stored (the
	 * wp_posts row and its SpacePress postmeta, or the table row), and holds the lock.
	 */
	public static function unchanged( string $collection, int|string $pk ): void {
		$store = db()->store();
		if ( ! $store instanceof CompositeStore ) {
			return;
		}
		if ( $store->isPostBacked( $collection ) ) {
			$queries      = array(
				array( 'SELECT * FROM `' . $store->db->wpdb()->posts . '` WHERE ID = ?', array( (int) $pk ) ),
				array( 'SELECT meta_id, meta_key, meta_value FROM `' . $store->db->wpdb()->postmeta . "` WHERE post_id = ? AND (meta_key LIKE 'sp\\_%' OR meta_key LIKE '\\_sp\\_%') ORDER BY meta_id", array( (int) $pk ) ),
			);
			$shadow_table = $store->posts->shadow()->is_ready( $collection ) ? $store->posts->shadow()->table( $collection ) : null;
			if ( null !== $shadow_table ) {
				$queries[] = array( 'SELECT * FROM `' . $shadow_table . '` WHERE post_id = ?', array( (int) $pk ) );
			}
		} else {
			$queries = array( array( 'SELECT * FROM `' . $store->tables->table( $collection ) . '` WHERE `' . db()->schema()->collection( $collection )['primaryKey'] . '` = ?', array( $pk ) ) );
		}
		foreach ( $queries as [$sql, $params] ) {
			if ( Js::jsonStringify( $store->db->run( $sql, $params ) ) !== Js::jsonStringify( $store->db->run( $sql . ' FOR UPDATE', $params ) ) ) {
				throw self::conflict();
			}
		}
	}

	/**
	 * Every member of $row's group as currently committed (locked), as locale => pk. Throws when a
	 * member exists that this request's snapshot can't see.
	 *
	 * @param array<string, int|string> $seen locale => pk as this request sees the group
	 * @return array<string, int|string>
	 */
	public static function members( string $collection, array $row, array $seen ): array {
		$store = db()->store();
		if ( ! $store instanceof CompositeStore ) {
			return $seen;
		}
		$pk = db()->schema()->collection( $collection )['primaryKey'];
		if ( $store->isPostBacked( $collection ) ) {
			$current = \SpacePress\Wp\Polylang::locked( $store->db, array_map( 'intval', array_values( $seen ) ) );
		} else {
			$current = array();
			if ( ( $row['translationGroup'] ?? null ) !== null ) {
				foreach ( $store->db->run( 'SELECT `' . $pk . '` AS pk, `locale` FROM `' . $store->tables->table( $collection ) . '` WHERE `translationGroup` = ? FOR UPDATE', array( $row['translationGroup'] ) ) as $r ) {
					$current[ (string) $r['locale'] ] = \SpacePress\Schema::decode( db()->schema()->collection( $collection )['columns'][ $pk ], $r['pk'] );
				}
			}
			$current += $seen;
		}
		if ( array_diff( array_map( 'strval', $current ), array_map( 'strval', $seen ) ) !== array() ) {
			throw self::conflict();
		}

		return $current;
	}

	private static function conflict(): HttpError {
		return new HttpError( 409, 'conflict', 'The translation group changed while this request ran; retry it' );
	}
}
