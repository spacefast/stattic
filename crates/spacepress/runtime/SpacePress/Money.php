<?php

declare(strict_types=1);

namespace SpacePress;

final class Money {

	private const MAX_MINOR_UNITS = '9007199254740991';

	public static function parse_minor_units( mixed $text, mixed $format ): int|float {
		[$scale, $decimal, $group] = self::notation( $format );
		if ( ! is_string( $text ) || strlen( $text ) > 256 ) {
			throw HttpError::invalidInput( 'Money input must be decimal text of at most 256 bytes.' );
		}
		$integer  = '' === $group ? '[0-9]+' : '(?:[0-9]+|[0-9]{1,3}(?:' . preg_quote( $group, '/' ) . '[0-9]{3})+)';
		$fraction = 0 === $scale ? '' : '(?:' . preg_quote( $decimal, '/' ) . '([0-9]{1,' . $scale . '}))?';
		if ( ! preg_match( '/\A([+-]?)(' . $integer . ')' . $fraction . '\z/', $text, $parts ) ) {
			throw HttpError::invalidInput( 'Invalid decimal amount, grouping or fractional precision.' );
		}
		$whole  = '' === $group ? $parts[2] : str_replace( $group, '', $parts[2] );
		$digits = ltrim( $whole . str_pad( $parts[3] ?? '', $scale, '0' ), '0' );
		$limit  = self::MAX_MINOR_UNITS;
		if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) {
			throw HttpError::invalidInput( 'Minor units exceed the JavaScript safe integer range.' );
		}
		// Only convert after the safe-integer check. On 32-bit PHP the JS number may
		// require a double here, but every digit in this range is exactly representable.
		$minor = '' === $digits ? 0 : +$digits;
		return '-' === $parts[1] ? -$minor : $minor;
	}

	public static function format_minor_units( mixed $minor_units, mixed $format ): string {
		[$scale, $decimal, $group] = self::notation( $format );
		if ( ! Js::isInteger( $minor_units ) || $minor_units < -self::MAX_MINOR_UNITS || $minor_units > self::MAX_MINOR_UNITS ) {
			throw HttpError::invalidInput( 'Minor units must be a JavaScript safe integer.' );
		}
		$magnitude = abs( $minor_units );
		// PHP can carry a JS integer as a double. Printing its integer digits is exact
		// after the check above, including beyond PHP_INT_MAX on a 32-bit host.
		$digits = is_int( $magnitude ) ? (string) $magnitude : sprintf( '%.0F', $magnitude );
		$digits = str_pad( $digits, $scale + 1, '0', STR_PAD_LEFT );
		$whole  = 0 === $scale ? $digits : substr( $digits, 0, -$scale );
		if ( '' !== $group ) {
			$whole = preg_replace( '/(?<=[0-9])(?=(?:[0-9]{3})+\z)/', $group, $whole );
		}
		return ( $minor_units < 0 ? '-' : '' ) . $whole . ( 0 === $scale ? '' : $decimal . substr( $digits, -$scale ) );
	}

	private static function notation( mixed $format ): array {
		$fields = Seam::container( $format );
		if ( ! is_array( $fields ) ) {
			throw HttpError::invalidInput( 'Money format must be an object.' );
		}
		$scale   = $fields['scale'] ?? null;
		$decimal = $fields['decimalSeparator'] ?? null;
		$group   = $fields['groupSeparator'] ?? null;
		if ( ! Js::isInteger( $scale ) || $scale < 0 || $scale > 12 ) {
			throw HttpError::invalidInput( 'Money scale must be an integer from 0 to 12.' );
		}
		if ( ! in_array( $decimal, array( '.', ',' ), true ) || $group === $decimal
			|| ! in_array( $group, array( '', '.', ',', "'", '’', ' ', "\u{00a0}", "\u{202f}" ), true ) ) {
			throw HttpError::invalidInput( 'Invalid or overlapping decimal and grouping separators.' );
		}
		return array( (int) $scale, $decimal, $group );
	}
}
