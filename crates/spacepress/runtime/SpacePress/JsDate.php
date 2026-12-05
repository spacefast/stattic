<?php

declare(strict_types=1);

namespace SpacePress;

/**
 * A JavaScript Date value backed by epoch milliseconds and PHP's DateTimeImmutable.
 *
 * Keeps `$milliseconds` as the single serialized property so receipts and snapshots
 * stay compact and deterministic.
 */
final class JsDate {

	private const MAX_TIME = 8640000000000000.0;

	public function __construct( public int|float $milliseconds ) {}

	/** Clip a timestamp to the ECMAScript ±8.64e15 ms range, truncating toward zero. */
	public static function time_clip( float $t ): int|float {
		if ( ! is_finite( $t ) || abs( $t ) > self::MAX_TIME ) {
			return NAN;
		}
		$clipped = (int) Js::trunc( $t );
		return 0 === $clipped ? 0 : $clipped;
	}

	/**
	 * `Date.UTC(year, month = 0, day = 1, hours = 0, minutes = 0, seconds = 0, ms = 0)`.
	 *
	 * @param mixed ...$args
	 */
	public static function utc( mixed ...$args ): int|float {
		if ( array() === $args ) {
			return NAN;
		}
		$n = array();
		for ( $i = 0, $count = min( count( $args ), 7 ); $i < $count; $i++ ) {
			$v = (float) Js::toNumber( $args[ $i ] );
			if ( ! is_finite( $v ) ) {
				return NAN;
			}
			$n[] = $v;
		}
		$y  = Js::trunc( $n[0] );
		$mo = isset( $n[1] ) ? Js::trunc( $n[1] ) : 0.0;
		$d  = isset( $n[2] ) ? Js::trunc( $n[2] ) : 1.0;
		$h  = isset( $n[3] ) ? Js::trunc( $n[3] ) : 0.0;
		$mi = isset( $n[4] ) ? Js::trunc( $n[4] ) : 0.0;
		$s  = isset( $n[5] ) ? Js::trunc( $n[5] ) : 0.0;
		$ms = isset( $n[6] ) ? Js::trunc( $n[6] ) : 0.0;
		if ( $y >= 0.0 && $y <= 99.0 ) {
			$y += 1900.0;
		}
		return self::make_utc_ms( $y, $mo, $d, $h, $mi, $s, $ms );
	}

	/**
	 * Multi-argument `new Date(year, month, day = 1, hours = 0, minutes = 0, seconds = 0, ms = 0)`
	 * in the local PHP timezone via `DateTimeImmutable`.
	 *
	 * @param mixed ...$args
	 */
	public static function from_components( mixed ...$args ): self {
		$n = array();
		for ( $i = 0, $count = min( count( $args ), 7 ); $i < $count; $i++ ) {
			$v = (float) Js::toNumber( $args[ $i ] );
			if ( ! is_finite( $v ) ) {
				return new self( NAN );
			}
			$n[] = $v;
		}
		$y  = Js::trunc( $n[0] );
		$mo = isset( $n[1] ) ? Js::trunc( $n[1] ) : 0.0;
		$d  = isset( $n[2] ) ? Js::trunc( $n[2] ) : 1.0;
		$h  = isset( $n[3] ) ? Js::trunc( $n[3] ) : 0.0;
		$mi = isset( $n[4] ) ? Js::trunc( $n[4] ) : 0.0;
		$s  = isset( $n[5] ) ? Js::trunc( $n[5] ) : 0.0;
		$ms = isset( $n[6] ) ? Js::trunc( $n[6] ) : 0.0;
		if ( $y >= 0.0 && $y <= 99.0 ) {
			$y += 1900.0;
		}
		return new self( self::make_local_ms( $y, $mo, $d, $h, $mi, $s, $ms ) );
	}

	/**
	 * `Date.parse(str)` and single-string `new Date(str)`.
	 * Handles ECMAScript ISO-8601 first (date-only is UTC; date-time without zone is local),
	 * then falls back to `DateTimeImmutable` for RFC 2822 and common date formats; invalid strings return `NAN`.
	 */
	public static function parse( string $s ): int|float {
		$trimmed = trim( $s );
		if ( '' === $trimmed ) {
			return NAN;
		}
		$re = '/^([+-]\d{6}|\d{4})(?:-(\d{2})(?:-(\d{2}))?)?'
			. '(?:T(\d{2}):(\d{2})(?::(\d{2})(?:\.(\d+))?)?(Z|[+-]\d{2}:\d{2})?)?$/D';
		if ( preg_match( $re, $s, $m ) === 1 ) {
			if ( str_starts_with( $s, '-000000' ) ) {
				return NAN;
			}
			$has_time = ( $m[4] ?? '' ) !== '';
			if ( $has_time && ( ( $m[2] ?? '' ) === '' || ( $m[3] ?? '' ) === '' ) ) {
				return NAN;
			}
			$y        = (int) $m[1];
			$mo       = ( $m[2] ?? '' ) === '' ? 1 : (int) $m[2];
			$d        = ( $m[3] ?? '' ) === '' ? 1 : (int) $m[3];
			$h        = (int) ( $m[4] ?? 0 );
			$mi       = (int) ( $m[5] ?? 0 );
			$sec      = (int) ( $m[6] ?? 0 );
			$fraction = $m[7] ?? '';
			$ms       = '' === $fraction ? 0 : (int) substr( $fraction . '00', 0, 3 );
			if ( $mo < 1 || $mo > 12 || $d < 1 || $d > 31 || $mi > 59 || $sec > 59
				|| $h > 24 || ( 24 === $h && ( $mi + $sec > 0 || trim( $fraction, '0' ) !== '' ) ) ) {
				return NAN;
			}
			$zone = $m[8] ?? '';
			if ( $has_time && '' === $zone ) {
				return self::make_local_ms( (float) $y, (float) ( $mo - 1 ), (float) $d, (float) $h, (float) $mi, (float) $sec, (float) $ms );
			}
			$offset = 0;
			if ( '' !== $zone && 'Z' !== $zone ) {
				$zh = (int) substr( $zone, 1, 2 );
				$zm = (int) substr( $zone, -2 );
				if ( $zh > 23 || $zm > 59 ) {
					return NAN;
				}
				$offset = ( '-' === $zone[0] ? -1 : 1 ) * ( $zh * 60 + $zm ) * 60000;
			}
			$days = self::days_from_civil( $y, $mo, 1 ) + $d - 1;
			return self::time_clip( (float) ( $days * 86400000 + ( ( $h * 60 + $mi ) * 60 + $sec ) * 1000 + $ms - $offset ) );
		}

		// Reject PHP-only relative keywords and `@timestamp` syntax that JS Date.parse never accepts.
		if ( ! preg_match( '/\d/', $trimmed ) || str_starts_with( $trimmed, '@' )
			|| preg_match( '/^(?:now|today|tomorrow|yesterday|first|last|next|previous|this|ago)\b/i', $trimmed ) === 1
			|| preg_match( '/^[+-]\s*\d+\s+[a-z]/i', $trimmed ) === 1 ) {
			return NAN;
		}
		// Reject ISO-like strings with invalid hour 24+ or non-zero minute/second at 24:00, or malformed `YYYYT...`.
		if ( preg_match( '/^\d{4}T/i', $trimmed ) === 1 ) {
			return NAN;
		}
		if ( preg_match( '/\b24:(?:0*[1-9]|[0-9]{2}:0*[1-9]|[0-9]{2}:[0-9]{2}\.0*[1-9])/', $trimmed ) === 1 ) {
			return NAN;
		}
		// Strip trailing JS timezone parenthetical like `(Coordinated Universal Time)` that PHP dislikes.
		$candidate = preg_replace( '/\s*\([^)]*\)\s*$/', '', $trimmed ) ?? $trimmed;
		try {
			$dt = new \DateTimeImmutable( $candidate, self::local_tz() );
		} catch ( \Throwable ) {
			return NAN;
		}
		$sec = $dt->getTimestamp();
		$ms  = (int) floor( (int) $dt->format( 'u' ) / 1000 );
		return self::time_clip( (float) ( $sec * 1000 + $ms ) );
	}

	// ---------------------------------------------------------------- getters

	public function getTime(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->milliseconds;
	}

	public function valueOf(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->milliseconds;
	}

	public function getUTCFullYear(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( true );
		return null === $dt ? NAN : (int) $dt->format( 'Y' );
	}

	public function getUTCMonth(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( true );
		return null === $dt ? NAN : (int) $dt->format( 'n' ) - 1;
	}

	public function getUTCDate(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( true );
		return null === $dt ? NAN : (int) $dt->format( 'j' );
	}

	public function getUTCDay(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( true );
		return null === $dt ? NAN : (int) $dt->format( 'w' );
	}

	public function getUTCHours(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( true );
		return null === $dt ? NAN : (int) $dt->format( 'G' );
	}

	public function getUTCMinutes(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( true );
		return null === $dt ? NAN : (int) $dt->format( 'i' );
	}

	public function getUTCSeconds(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( true );
		return null === $dt ? NAN : (int) $dt->format( 's' );
	}

	public function getUTCMilliseconds(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$t = self::time_clip( (float) $this->milliseconds );
		if ( is_float( $t ) ) {
			return NAN;
		}
		$ms = $t % 1000;
		return $ms < 0 ? $ms + 1000 : $ms;
	}

	public function getFullYear(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		return null === $dt ? NAN : (int) $dt->format( 'Y' );
	}

	public function getYear(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		return null === $dt ? NAN : (int) $dt->format( 'Y' ) - 1900;
	}

	public function getMonth(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		return null === $dt ? NAN : (int) $dt->format( 'n' ) - 1;
	}

	public function getDate(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		return null === $dt ? NAN : (int) $dt->format( 'j' );
	}

	public function getDay(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		return null === $dt ? NAN : (int) $dt->format( 'w' );
	}

	public function getHours(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		return null === $dt ? NAN : (int) $dt->format( 'G' );
	}

	public function getMinutes(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		return null === $dt ? NAN : (int) $dt->format( 'i' );
	}

	public function getSeconds(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		return null === $dt ? NAN : (int) $dt->format( 's' );
	}

	public function getMilliseconds(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->getUTCMilliseconds();
	}

	public function getTimezoneOffset(): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		if ( null === $dt ) {
			return NAN;
		}
		$offset = (int) intdiv( $dt->getOffset(), 60 );
		return 0 === $offset ? 0 : -$offset;
	}

	// ---------------------------------------------------------------- setters

	public function setTime( mixed $time = JsUndefined::Value ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$this->milliseconds = self::time_clip( (float) Js::toNumber( $time ) );
		return $this->milliseconds;
	}

	public function setUTCMilliseconds( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( true, false, 6, $args );
	}

	public function setUTCSeconds( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( true, false, 5, $args );
	}

	public function setUTCMinutes( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( true, false, 4, $args );
	}

	public function setUTCHours( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( true, false, 3, $args );
	}

	public function setUTCDate( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( true, false, 2, $args );
	}

	public function setUTCMonth( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( true, false, 1, $args );
	}

	public function setUTCFullYear( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( true, true, 0, $args );
	}

	public function setMilliseconds( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( false, false, 6, $args );
	}

	public function setSeconds( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( false, false, 5, $args );
	}

	public function setMinutes( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( false, false, 4, $args );
	}

	public function setHours( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( false, false, 3, $args );
	}

	public function setDate( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( false, false, 2, $args );
	}

	public function setMonth( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( false, false, 1, $args );
	}

	public function setFullYear( mixed ...$args ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->set_components( false, true, 0, $args );
	}

	public function setYear( mixed $year = JsUndefined::Value ): int|float { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$y = (float) Js::toNumber( $year );
		if ( ! is_finite( $y ) ) {
			$this->milliseconds = NAN;
			return NAN;
		}
		$yi = Js::trunc( $y );
		if ( $yi >= 0.0 && $yi <= 99.0 ) {
			$yi += 1900.0;
		}
		return $this->setFullYear( $yi );
	}

	// ---------------------------------------------------------------- formatting

	public function toISOString(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return Js::iso( $this->milliseconds );
	}

	public function toJSON(): ?string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return Js::dateJSON( $this->milliseconds );
	}

	public function toUTCString(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( true );
		if ( null === $dt ) {
			return 'Invalid Date';
		}
		return sprintf(
			'%s, %s %s %s %s GMT',
			$dt->format( 'D' ),
			$dt->format( 'd' ),
			$dt->format( 'M' ),
			self::format_year( (int) $dt->format( 'Y' ) ),
			$dt->format( 'H:i:s' ),
		);
	}

	public function toGMTString(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		return $this->toUTCString();
	}

	public function toDateString(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		if ( null === $dt ) {
			return 'Invalid Date';
		}
		return sprintf(
			'%s %s %s %s',
			$dt->format( 'D' ),
			$dt->format( 'M' ),
			$dt->format( 'd' ),
			self::format_year( (int) $dt->format( 'Y' ) ),
		);
	}

	public function toTimeString(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		if ( null === $dt ) {
			return 'Invalid Date';
		}
		$tz_name = $dt->getTimezone()->getName();
		if ( 'UTC' === $tz_name ) {
			$tz_name = 'Coordinated Universal Time';
		}
		return $dt->format( 'H:i:s \G\M\TO' ) . ' (' . $tz_name . ')';
	}

	public function toString(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		$dt = $this->to_datetime( false );
		if ( null === $dt ) {
			return 'Invalid Date';
		}
		return $this->toDateString() . ' ' . $this->toTimeString();
	}

	public function toLocaleString( mixed $locales = JsUndefined::Value, mixed $options = JsUndefined::Value ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		if ( ! is_finite( (float) $this->milliseconds ) ) {
			return 'Invalid Date';
		}
		return JsIntl::format_date_locale( $this->milliseconds, $locales, $options, 'all' );
	}

	public function toLocaleDateString( mixed $locales = JsUndefined::Value, mixed $options = JsUndefined::Value ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		if ( ! is_finite( (float) $this->milliseconds ) ) {
			return 'Invalid Date';
		}
		return JsIntl::format_date_locale( $this->milliseconds, $locales, $options, 'date' );
	}

	public function toLocaleTimeString( mixed $locales = JsUndefined::Value, mixed $options = JsUndefined::Value ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Date API name.
		if ( ! is_finite( (float) $this->milliseconds ) ) {
			return 'Invalid Date';
		}
		return JsIntl::format_date_locale( $this->milliseconds, $locales, $options, 'time' );
	}

	// ---------------------------------------------------------------- internals

	private static function format_year( int $year ): string {
		if ( $year < 0 ) {
			return '-' . sprintf( '%04d', abs( $year ) );
		}
		return sprintf( '%04d', $year );
	}

	private static function local_tz(): \DateTimeZone {
		return new \DateTimeZone( date_default_timezone_get() );
	}

	private function to_datetime( bool $utc ): ?\DateTimeImmutable {
		$t = self::time_clip( (float) $this->milliseconds );
		if ( is_float( $t ) ) {
			return null;
		}
		$sec = intdiv( $t, 1000 );
		$rem = $t % 1000;
		if ( $rem < 0 ) {
			--$sec;
		}
		$tz = $utc ? new \DateTimeZone( 'UTC' ) : self::local_tz();
		return ( new \DateTimeImmutable( '@' . $sec ) )->setTimezone( $tz );
	}

	/**
	 * Shared component setter for both UTC and local setters.
	 * Slot order: [0: year, 1: month (0..11), 2: day, 3: hour, 4: min, 5: sec, 6: ms].
	 *
	 * @param list<mixed> $args
	 */
	private function set_components( bool $utc, bool $allow_from_nan, int $start_slot, array $args ): int|float {
		$max_slots = match ( $start_slot ) {
			0 => 3, // year, month?, day?
			1 => 2, // month, day?
			2 => 1, // day
			3 => 4, // hour, min?, sec?, ms?
			4 => 3, // min, sec?, ms?
			5 => 2, // sec, ms?
			default => 1, // ms
		};
		$given     = array();
		$arg_count = min( count( $args ), $max_slots );
		if ( 0 === $arg_count ) {
			$this->milliseconds = NAN;
			return NAN;
		}
		// Per ECMA-262, evaluate all provided arguments to numbers before checking validity.
		$all_finite = true;
		for ( $i = 0; $i < $arg_count; $i++ ) {
			$v = (float) Js::toNumber( $args[ $i ] );
			if ( ! is_finite( $v ) ) {
				$all_finite = false;
			}
			$given[] = $v;
		}
		$dt = $this->to_datetime( $utc );
		if ( null === $dt ) {
			if ( ! $allow_from_nan ) {
				return NAN;
			}
			$parts = array( 1970.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0 );
		} else {
			$t     = (int) self::time_clip( (float) $this->milliseconds );
			$ms    = $t % 1000;
			$ms    = $ms < 0 ? $ms + 1000 : $ms;
			$parts = array(
				(float) (int) $dt->format( 'Y' ),
				(float) ( (int) $dt->format( 'n' ) - 1 ),
				(float) (int) $dt->format( 'j' ),
				(float) (int) $dt->format( 'G' ),
				(float) (int) $dt->format( 'i' ),
				(float) (int) $dt->format( 's' ),
				(float) $ms,
			);
		}
		if ( ! $all_finite ) {
			$this->milliseconds = NAN;
			return NAN;
		}
		for ( $i = 0; $i < $arg_count; $i++ ) {
			$parts[ $start_slot + $i ] = Js::trunc( $given[ $i ] );
		}
		$this->milliseconds = $utc
			? self::make_utc_ms( $parts[0], $parts[1], $parts[2], $parts[3], $parts[4], $parts[5], $parts[6] )
			: self::make_local_ms( $parts[0], $parts[1], $parts[2], $parts[3], $parts[4], $parts[5], $parts[6] );
		return $this->milliseconds;
	}

	private static function make_utc_ms( float $y, float $mo, float $d, float $h, float $mi, float $s, float $ms ): int|float {
		$ym = $y + floor( $mo / 12.0 );
		$mn = (int) ( fmod( $mo, 12.0 ) );
		if ( $mn < 0 ) {
			$mn += 12;
		}
		if ( ! is_finite( $ym ) || abs( $ym ) > 300000.0 ) {
			return NAN;
		}
		$day  = (float) self::days_from_civil( (int) $ym, $mn + 1, 1 ) + $d - 1.0;
		$time = ( ( $h * 60.0 + $mi ) * 60.0 + $s ) * 1000.0 + $ms;
		return self::time_clip( $day * 86400000.0 + $time );
	}

	private static function make_local_ms( float $y, float $mo, float $d, float $h, float $mi, float $s, float $ms ): int|float {
		$local_ms = self::make_utc_ms( $y, $mo, $d, $h, $mi, $s, $ms );
		if ( is_float( $local_ms ) ) {
			return NAN;
		}
		$tz = self::local_tz();
		if ( 'UTC' === $tz->getName() ) {
			return $local_ms;
		}
		$days          = intdiv( $local_ms, 86400000 ) - ( $local_ms % 86400000 < 0 ? 1 : 0 );
		$rem           = $local_ms - $days * 86400000;
		[$yr, $m, $dy] = self::civil_from_days( $days );
		$hr            = intdiv( $rem, 3600000 );
		$mn            = intdiv( $rem, 60000 ) % 60;
		$sc            = intdiv( $rem, 1000 ) % 60;
		$frac_ms       = $rem % 1000;
		$dt            = ( new \DateTimeImmutable( '@0' ) )
			->setTimezone( $tz )
			->setDate( $yr, $m, $dy )
			->setTime( $hr, $mn, $sc );
		return self::time_clip( (float) ( $dt->getTimestamp() * 1000 + $frac_ms ) );
	}

	private static function days_from_civil( int $y, int $m, int $d ): int {
		$y  -= $m <= 2 ? 1 : 0;
		$era = intdiv( $y >= 0 ? $y : $y - 399, 400 );
		$yoe = $y - $era * 400;
		$doy = intdiv( 153 * ( $m + ( $m > 2 ? -3 : 9 ) ) + 2, 5 ) + $d - 1;
		$doe = $yoe * 365 + intdiv( $yoe, 4 ) - intdiv( $yoe, 100 ) + $doy;

		return $era * 146097 + $doe - 719468;
	}

	/** @return array{int, int, int} */
	private static function civil_from_days( int $z ): array {
		$z  += 719468;
		$era = intdiv( $z >= 0 ? $z : $z - 146096, 146097 );
		$doe = $z - $era * 146097;
		$yoe = intdiv( $doe - intdiv( $doe, 1460 ) + intdiv( $doe, 36524 ) - intdiv( $doe, 146096 ), 365 );
		$doy = $doe - ( 365 * $yoe + intdiv( $yoe, 4 ) - intdiv( $yoe, 100 ) );
		$mp  = intdiv( 5 * $doy + 2, 153 );
		$d   = $doy - intdiv( 153 * $mp + 2, 5 ) + 1;
		$m   = $mp + ( $mp < 10 ? 3 : -9 );

		return array( $yoe + $era * 400 + ( $m <= 2 ? 1 : 0 ), $m, $d );
	}
}
