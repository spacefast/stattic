<?php

declare(strict_types=1);

namespace SpacePress;

/**
 * ECMAScript Internationalization API (`Intl`) backed by PHP's `ext-intl` (ICU).
 *
 * Implements `Intl.DateTimeFormat`, `Intl.NumberFormat`, `Intl.Collator`, and
 * `Intl.PluralRules`, plus the `toLocaleString` / `localeCompare` entry points.
 */
final class JsIntl {

	/** ECMA-402 Table 2 sanctioned single unit identifiers mapped to ICU CLDR unit identifiers. */
	private const SANCTIONED_UNITS = array(
		'acre'              => 'area-acre',
		'bit'               => 'digital-bit',
		'byte'              => 'digital-byte',
		'celsius'           => 'temperature-celsius',
		'centimeter'        => 'length-centimeter',
		'day'               => 'duration-day',
		'degree'            => 'angle-degree',
		'fahrenheit'        => 'temperature-fahrenheit',
		'fluid-ounce'       => 'volume-fluid-ounce',
		'foot'              => 'length-foot',
		'gallon'            => 'volume-gallon',
		'gigabit'           => 'digital-gigabit',
		'gigabyte'          => 'digital-gigabyte',
		'gram'              => 'mass-gram',
		'hectare'           => 'area-hectare',
		'hour'              => 'duration-hour',
		'inch'              => 'length-inch',
		'kilobit'           => 'digital-kilobit',
		'kilobyte'          => 'digital-kilobyte',
		'kilogram'          => 'mass-kilogram',
		'kilometer'         => 'length-kilometer',
		'liter'             => 'volume-liter',
		'megabit'           => 'digital-megabit',
		'megabyte'          => 'digital-megabyte',
		'meter'             => 'length-meter',
		'microsecond'       => 'duration-microsecond',
		'mile'              => 'length-mile',
		'mile-scandinavian' => 'length-mile-scandinavian',
		'milliliter'        => 'volume-milliliter',
		'millimeter'        => 'length-millimeter',
		'millisecond'       => 'duration-millisecond',
		'minute'            => 'duration-minute',
		'month'             => 'duration-month',
		'nanosecond'        => 'duration-nanosecond',
		'ounce'             => 'mass-ounce',
		'percent'           => 'concentr-percent',
		'petabyte'          => 'digital-petabyte',
		'pound'             => 'mass-pound',
		'second'            => 'duration-second',
		'stone'             => 'mass-stone',
		'terabit'           => 'digital-terabit',
		'terabyte'          => 'digital-terabyte',
		'week'              => 'duration-week',
		'yard'              => 'length-yard',
		'year'              => 'duration-year',
	);

	private const DATE_PART_START = "\u{E000}";
	private const DATE_PART_END   = "\u{E001}";

	public readonly string $kind;
	public readonly string $locale;
	private string $icu_locale;
	/** @var array<string, mixed> */
	private array $resolved;
	private ?\IntlDateFormatter $date_formatter = null;
	private ?\DateTimeZone $date_tz             = null;
	private ?\NumberFormatter $number_formatter = null;
	private ?\Collator $collator                = null;
	private string $number_style                = 'decimal';
	private ?string $currency                   = null;
	private string $currency_display            = 'symbol';
	private string $currency_sign               = 'standard';
	private ?string $unit                       = null;
	private string $unit_display                = 'short';
	private string $sign_display                = 'auto';
	private string $notation                    = 'standard';
	private string $compact_display             = 'short';
	private bool $use_grouping                  = true;
	private int $min_int                        = 1;
	private int $min_frac                       = 0;
	private int $max_frac                       = 3;
	private ?int $min_sig                       = null;
	private ?int $max_sig                       = null;
	private bool $explicit_frac                 = false;
	private string $number_skeleton             = '';
	private string $plural_type                 = 'cardinal';
	/** @var array<string, string> */
	private array $plural_rules      = array();
	private ?\Closure $bound_format  = null;
	private ?\Closure $bound_compare = null;

	/** @param array<string, mixed> $resolved */
	private function __construct( string $kind, string $locale, string $icu_locale, array $resolved ) {
		$this->kind       = $kind;
		$this->locale     = $locale;
		$this->icu_locale = $icu_locale;
		$this->resolved   = $resolved;
	}

	private static function require_intl(): void {
		if ( ! extension_loaded( 'intl' ) ) {
			throw new JsError( 'Intl requires the PHP intl extension', 'RangeError' );
		}
	}

	/** Construct one of the supported `Intl.*` formatters. */
	public static function construct( string $kind, mixed $locales = JsUndefined::Value, mixed $options = JsUndefined::Value ): self {
		self::require_intl();
		return match ( $kind ) {
			'DateTimeFormat' => self::create_date_time_format( $locales, $options, 'default' ),
			'NumberFormat'   => self::create_number_format( $locales, $options ),
			'Collator'       => self::create_collator( $locales, $options ),
			'PluralRules'    => self::create_plural_rules( $locales, $options ),
			default          => throw new JsError( "Intl.$kind is not a constructor", 'TypeError' ),
		};
	}

	/** `Intl.<Kind>.supportedLocalesOf(locales, options?)`. */
	public static function supported_locales_of( string $kind, mixed $locales = JsUndefined::Value, mixed $options = JsUndefined::Value ): JsArray {
		self::require_intl();
		if ( ! in_array( $kind, array( 'DateTimeFormat', 'NumberFormat', 'Collator', 'PluralRules' ), true ) ) {
			throw new JsError( "Intl.$kind is not supported", 'TypeError' );
		}
		if ( JsUndefined::Value !== $options ) {
			$opts = self::read_options( $options );
			if ( array_key_exists( 'localeMatcher', $opts ) && JsUndefined::Value !== $opts['localeMatcher'] && ! in_array( $opts['localeMatcher'], array( 'lookup', 'best fit' ), true ) ) {
				throw new JsError( 'Invalid localeMatcher option', 'RangeError' );
			}
		}
		$tags = self::canonicalize_locale_list( $locales );
		$out  = array();
		foreach ( $tags as $tag ) {
			[$base] = self::split_locale_extensions( $tag );
			if ( null !== self::best_available_locale( $kind, $base ) ) {
				$out[] = $tag;
			}
		}
		return new JsArray( $out );
	}

	/** `Date.prototype.toLocaleString` / `toLocaleDateString` / `toLocaleTimeString`. */
	public static function format_date_locale( int|float $milliseconds, mixed $locales, mixed $options, string $mode ): string {
		self::require_intl();
		$fmt = self::create_date_time_format( $locales, $options, $mode );
		return $fmt->format( $milliseconds );
	}

	/** `Number.prototype.toLocaleString` / `BigInt.prototype.toLocaleString`. */
	public static function format_number_locale( int|float|JsBigInt $value, mixed $locales, mixed $options ): string {
		self::require_intl();
		$fmt = self::create_number_format( $locales, $options );
		return $fmt->format( $value );
	}

	/** `String.prototype.localeCompare(that, locales?, options?)`. */
	public static function locale_compare( string $a, string $b, mixed $locales = JsUndefined::Value, mixed $options = JsUndefined::Value ): int {
		self::require_intl();
		$col = self::create_collator( $locales, $options );
		return $col->compare( $a, $b );
	}

	// ---------------------------------------------------------------- public JS methods

	public function format( mixed $value = JsUndefined::Value ): string {
		if ( 'DateTimeFormat' === $this->kind ) {
			return $this->format_date( $value );
		}
		if ( 'NumberFormat' === $this->kind ) {
			return $this->format_number( $value );
		}
		throw new JsError( 'format is not a function', 'TypeError' );
	}

	public function formatToParts( mixed $value = JsUndefined::Value ): JsArray { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Intl API name.
		if ( 'DateTimeFormat' === $this->kind ) {
			return $this->format_date_to_parts( $value );
		}
		if ( 'NumberFormat' === $this->kind ) {
			return $this->format_number_to_parts( $value );
		}
		throw new JsError( 'formatToParts is not a function', 'TypeError' );
	}

	public function compare( mixed $a = JsUndefined::Value, mixed $b = JsUndefined::Value ): int {
		if ( 'Collator' !== $this->kind || null === $this->collator ) {
			throw new JsError( 'compare is not a function', 'TypeError' );
		}
		$cmp = $this->collator->compare( Js::str( $a ), Js::str( $b ) );
		if ( false === $cmp ) {
			return 0;
		}
		return $cmp < 0 ? -1 : ( $cmp > 0 ? 1 : 0 );
	}

	public function select( mixed $value = JsUndefined::Value ): string {
		if ( 'PluralRules' !== $this->kind ) {
			throw new JsError( 'select is not a function', 'TypeError' );
		}
		$n = (float) Js::toNumber( $value );
		if ( ! is_finite( $n ) ) {
			return 'other';
		}
		$formatted = $this->format_plural_decimal( abs( $n ) );
		$operands  = self::plural_operands_from_decimal( $formatted );
		foreach ( $this->plural_rules as $category => $rule ) {
			if ( self::eval_plural_rule( $rule, $operands ) ) {
				return $category;
			}
		}
		return 'other';
	}

	public function resolvedOptions(): JsObject { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- JS Intl API name.
		$copy = array();
		foreach ( $this->resolved as $k => $v ) {
			$copy[ $k ] = is_array( $v ) ? new JsArray( $v ) : $v;
		}
		return new JsObject( $copy );
	}

	/** Bound getter for `.format` / `.compare` property access (`dates.map(fmt.format)`). */
	public function get_property( string $key ): mixed {
		if ( 'format' === $key && ( 'DateTimeFormat' === $this->kind || 'NumberFormat' === $this->kind ) ) {
			return $this->bound_format ??= fn ( mixed $v = JsUndefined::Value ): string => $this->format( $v );
		}
		if ( 'compare' === $key && 'Collator' === $this->kind ) {
			return $this->bound_compare ??= fn ( mixed $a = JsUndefined::Value, mixed $b = JsUndefined::Value ): int => $this->compare( $a, $b );
		}
		return JsUndefined::Value;
	}

	/** Dynamic method dispatch helper. */
	public function call_method( string $name, array $args ): mixed {
		return match ( $name ) {
			'format'          => $this->format( array_key_exists( 0, $args ) ? $args[0] : JsUndefined::Value ),
			'formatToParts'   => $this->formatToParts( array_key_exists( 0, $args ) ? $args[0] : JsUndefined::Value ),
			'compare'         => $this->compare(
				array_key_exists( 0, $args ) ? $args[0] : JsUndefined::Value,
				array_key_exists( 1, $args ) ? $args[1] : JsUndefined::Value
			),
			'select'          => $this->select( array_key_exists( 0, $args ) ? $args[0] : JsUndefined::Value ),
			'resolvedOptions' => $this->resolvedOptions(),
			default           => throw new JsError( $name . ' is not a function', 'TypeError' ),
		};
	}

	// ---------------------------------------------------------------- DateTimeFormat

	private static function create_date_time_format( mixed $locales, mixed $options, string $mode ): self {
		$opts                               = self::read_options( $options );
		[$locale, $icu_locale, $u_keywords] = self::resolve_locale( 'DateTimeFormat', $locales, $opts );

		$tz_name = isset( $opts['timeZone'] ) && JsUndefined::Value !== $opts['timeZone']
			? Js::str( $opts['timeZone'] )
			: date_default_timezone_get();
		try {
			$tz = new \DateTimeZone( $tz_name );
		} catch ( \Throwable ) {
			throw new JsError( "Invalid time zone specified: $tz_name", 'RangeError' );
		}

		$kept_u_ext = array();

		// Resolve calendar once and apply to ICU locale for pattern generation, formatting, and resolvedOptions().
		if ( isset( $opts['calendar'] ) && JsUndefined::Value !== $opts['calendar'] ) {
			$calendar   = strtolower( Js::str( $opts['calendar'] ) );
			$icu_cal    = self::to_icu_calendar( $calendar );
			$icu_locale = self::with_unicode_ext( $icu_locale, 'calendar', $icu_cal );
			if ( isset( $u_keywords['ca'] ) && $u_keywords['ca'] === $calendar ) {
				$kept_u_ext['ca'] = $calendar;
			}
		} elseif ( isset( $u_keywords['ca'] ) ) {
			$calendar         = $u_keywords['ca'];
			$icu_cal          = self::to_icu_calendar( $calendar );
			$icu_locale       = self::with_unicode_ext( $icu_locale, 'calendar', $icu_cal );
			$kept_u_ext['ca'] = $calendar;
		} else {
			$cal_obj  = \IntlCalendar::createInstance( $tz, $icu_locale );
			$calendar = null !== $cal_obj ? self::from_icu_calendar( $cal_obj->getType() ) : 'gregory';
		}

		// Resolve numberingSystem and always override ICU keyword when explicitly specified (including 'latn').
		if ( isset( $opts['numberingSystem'] ) && JsUndefined::Value !== $opts['numberingSystem'] ) {
			$numbering  = strtolower( Js::str( $opts['numberingSystem'] ) );
			$icu_locale = self::with_unicode_ext( $icu_locale, 'numbers', $numbering );
			if ( isset( $u_keywords['nu'] ) && $u_keywords['nu'] === $numbering ) {
				$kept_u_ext['nu'] = $numbering;
			}
		} elseif ( isset( $u_keywords['nu'] ) ) {
			$numbering        = $u_keywords['nu'];
			$icu_locale       = self::with_unicode_ext( $icu_locale, 'numbers', $numbering );
			$kept_u_ext['nu'] = $numbering;
		} else {
			$numbering = self::default_numbering_system( $icu_locale );
		}

		$locale = self::attach_unicode_keywords( $locale, $kept_u_ext );

		$date_style = isset( $opts['dateStyle'] ) && JsUndefined::Value !== $opts['dateStyle'] ? Js::str( $opts['dateStyle'] ) : null;
		$time_style = isset( $opts['timeStyle'] ) && JsUndefined::Value !== $opts['timeStyle'] ? Js::str( $opts['timeStyle'] ) : null;

		$component_keys = array( 'weekday', 'era', 'year', 'month', 'day', 'dayPeriod', 'hour', 'minute', 'second', 'fractionalSecondDigits', 'timeZoneName' );
		$has_components = false;
		foreach ( $component_keys as $ck ) {
			if ( isset( $opts[ $ck ] ) && JsUndefined::Value !== $opts[ $ck ] ) {
				$has_components = true;
				break;
			}
		}
		if ( ( null !== $date_style || null !== $time_style ) && $has_components ) {
			throw new JsError( 'Invalid option: dateStyle/timeStyle cannot be combined with component options', 'TypeError' );
		}

		$resolved = array(
			'locale'          => $locale,
			'calendar'        => $calendar,
			'numberingSystem' => $numbering,
			'timeZone'        => $tz->getName(),
		);

		if ( null !== $date_style || null !== $time_style ) {
			$date_const = self::date_time_style_const( $date_style );
			$time_const = self::date_time_style_const( $time_style );
			if ( null !== $date_style ) {
				$resolved['dateStyle'] = $date_style;
			}
			if ( null !== $time_style ) {
				$resolved['timeStyle'] = $time_style;
			}
			$formatter = new \IntlDateFormatter( $icu_locale, $date_const, $time_const, $tz, \IntlDateFormatter::TRADITIONAL );
		} else {
			$skeleton = self::build_date_skeleton( $opts, $mode, $resolved );
			$pattern  = null;
			if ( class_exists( \IntlDatePatternGenerator::class ) ) {
				$gen     = new \IntlDatePatternGenerator( $icu_locale );
				$pattern = $gen->getBestPattern( $skeleton );
			}
			if ( ! is_string( $pattern ) || '' === $pattern ) {
				$pattern = $skeleton;
			}
			$formatter = new \IntlDateFormatter( $icu_locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $tz, \IntlDateFormatter::TRADITIONAL, $pattern );
		}

		$instance                 = new self( 'DateTimeFormat', $locale, $icu_locale, $resolved );
		$instance->date_formatter = $formatter;
		$instance->date_tz        = $tz;
		return $instance;
	}

	private static function to_icu_calendar( string $bcp_calendar ): string {
		return match ( $bcp_calendar ) {
			'gregory'  => 'gregorian',
			'ethioaa'  => 'ethiopic-amete-alem',
			'islamicc' => 'islamic-civil',
			default    => $bcp_calendar,
		};
	}

	private static function from_icu_calendar( string $icu_calendar ): string {
		return match ( $icu_calendar ) {
			'gregorian'           => 'gregory',
			'ethiopic-amete-alem' => 'ethioaa',
			default               => $icu_calendar,
		};
	}

	private static function date_time_style_const( ?string $style ): int {
		return match ( $style ) {
			null     => \IntlDateFormatter::NONE,
			'full'   => \IntlDateFormatter::FULL,
			'long'   => \IntlDateFormatter::LONG,
			'medium' => \IntlDateFormatter::MEDIUM,
			'short'  => \IntlDateFormatter::SHORT,
			default  => throw new JsError( "Value $style out of range for dateStyle/timeStyle", 'RangeError' ),
		};
	}

	/**
	 * @param array<string, mixed> $opts
	 * @param array<string, mixed> $resolved
	 */
	private static function build_date_skeleton( array $opts, string $mode, array &$resolved ): string {
		$skeleton = '';
		$str_opt  = static fn ( string $k ): ?string => isset( $opts[ $k ] ) && JsUndefined::Value !== $opts[ $k ] ? Js::str( $opts[ $k ] ) : null;

		$era = $str_opt( 'era' );
		if ( null !== $era ) {
			$skeleton .= match ( $era ) {
				'long'   => 'GGGG',
				'short'  => 'GGG',
				'narrow' => 'GGGGG',
				default  => throw new JsError( "Invalid era option: $era", 'RangeError' ),
			};
			$resolved['era'] = $era;
		}
		$weekday = $str_opt( 'weekday' );
		if ( null !== $weekday ) {
			$skeleton .= match ( $weekday ) {
				'long'   => 'EEEE',
				'short'  => 'EEE',
				'narrow' => 'EEEEE',
				default  => throw new JsError( "Invalid weekday option: $weekday", 'RangeError' ),
			};
			$resolved['weekday'] = $weekday;
		}
		$year = $str_opt( 'year' );
		if ( null !== $year ) {
			$skeleton .= match ( $year ) {
				'numeric' => 'y',
				'2-digit' => 'yy',
				default   => throw new JsError( "Invalid year option: $year", 'RangeError' ),
			};
			$resolved['year'] = $year;
		}
		$month = $str_opt( 'month' );
		if ( null !== $month ) {
			$skeleton .= match ( $month ) {
				'numeric' => 'M',
				'2-digit' => 'MM',
				'long'    => 'MMMM',
				'short'   => 'MMM',
				'narrow'  => 'MMMMM',
				default   => throw new JsError( "Invalid month option: $month", 'RangeError' ),
			};
			$resolved['month'] = $month;
		}
		$day = $str_opt( 'day' );
		if ( null !== $day ) {
			$skeleton .= match ( $day ) {
				'numeric' => 'd',
				'2-digit' => 'dd',
				default   => throw new JsError( "Invalid day option: $day", 'RangeError' ),
			};
			$resolved['day'] = $day;
		}

		$hour12     = isset( $opts['hour12'] ) && JsUndefined::Value !== $opts['hour12'] ? Js::truthy( $opts['hour12'] ) : null;
		$hour_cycle = $str_opt( 'hourCycle' );
		if ( null !== $hour_cycle && ! in_array( $hour_cycle, array( 'h11', 'h12', 'h23', 'h24' ), true ) ) {
			throw new JsError( "Invalid hourCycle option: $hour_cycle", 'RangeError' );
		}
		$hour_char = 'j';
		if ( true === $hour12 ) {
			$hour_char = 'h';
		} elseif ( false === $hour12 ) {
			$hour_char = 'H';
		} elseif ( null !== $hour_cycle ) {
			$hour_char = match ( $hour_cycle ) {
				'h11' => 'K',
				'h12' => 'h',
				'h23' => 'H',
				'h24' => 'k',
			};
		}

		$hour = $str_opt( 'hour' );
		if ( null !== $hour ) {
			$skeleton .= match ( $hour ) {
				'numeric' => $hour_char,
				'2-digit' => $hour_char . $hour_char,
				default   => throw new JsError( "Invalid hour option: $hour", 'RangeError' ),
			};
			$resolved['hour'] = $hour;
			if ( null !== $hour12 ) {
				$resolved['hour12'] = $hour12;
			}
			if ( null !== $hour_cycle ) {
				$resolved['hourCycle'] = $hour_cycle;
			}
		}
		$minute = $str_opt( 'minute' );
		if ( null !== $minute ) {
			$skeleton .= match ( $minute ) {
				'numeric' => 'm',
				'2-digit' => 'mm',
				default   => throw new JsError( "Invalid minute option: $minute", 'RangeError' ),
			};
			$resolved['minute'] = $minute;
		}
		$second = $str_opt( 'second' );
		if ( null !== $second ) {
			$skeleton .= match ( $second ) {
				'numeric' => 's',
				'2-digit' => 'ss',
				default   => throw new JsError( "Invalid second option: $second", 'RangeError' ),
			};
			$resolved['second'] = $second;
		}
		if ( isset( $opts['fractionalSecondDigits'] ) && JsUndefined::Value !== $opts['fractionalSecondDigits'] ) {
			$fd                                 = self::digit_opt( $opts['fractionalSecondDigits'], 1, 3, 'fractionalSecondDigits' );
			$resolved['fractionalSecondDigits'] = $fd;
			if ( null === $second ) {
				$skeleton .= 's';
			}
			$skeleton .= str_repeat( 'S', $fd );
		}
		$tz_opt = $str_opt( 'timeZoneName' );
		if ( null !== $tz_opt ) {
			$skeleton .= match ( $tz_opt ) {
				'short'        => 'z',
				'long'         => 'zzzz',
				'shortOffset'  => 'O',
				'longOffset'   => 'OOOO',
				'shortGeneric' => 'v',
				'longGeneric'  => 'vvvv',
				default        => throw new JsError( "Invalid timeZoneName option: $tz_opt", 'RangeError' ),
			};
			$resolved['timeZoneName'] = $tz_opt;
		}

		if ( '' === $skeleton ) {
			if ( 'time' === $mode ) {
				$skeleton           = $hour_char . 'ms';
				$resolved['hour']   = 'numeric';
				$resolved['minute'] = '2-digit';
				$resolved['second'] = '2-digit';
			} elseif ( 'all' === $mode ) {
				$skeleton           = 'yMd' . $hour_char . 'ms';
				$resolved['year']   = 'numeric';
				$resolved['month']  = 'numeric';
				$resolved['day']    = 'numeric';
				$resolved['hour']   = 'numeric';
				$resolved['minute'] = '2-digit';
				$resolved['second'] = '2-digit';
			} else {
				$skeleton          = 'yMd';
				$resolved['year']  = 'numeric';
				$resolved['month'] = 'numeric';
				$resolved['day']   = 'numeric';
			}
		}

		return $skeleton;
	}

	private function to_date_time( mixed $value ): \DateTimeImmutable {
		if ( JsUndefined::Value === $value ) {
			$ms = Js::now();
		} elseif ( $value instanceof JsDate ) {
			$ms = $value->milliseconds;
		} else {
			$ms = JsDate::time_clip( (float) Js::toNumber( $value ) );
		}
		$clipped = JsDate::time_clip( (float) $ms );
		if ( is_float( $clipped ) ) {
			throw new JsError( 'Invalid time value', 'RangeError' );
		}
		$sec    = intdiv( $clipped, 1000 );
		$rem_ms = $clipped % 1000;
		if ( $rem_ms < 0 ) {
			--$sec;
			$rem_ms += 1000;
		}
		$dt = \DateTimeImmutable::createFromFormat( 'U.u', sprintf( '%d.%06d', $sec, $rem_ms * 1000 ) );
		if ( false === $dt ) {
			$dt = new \DateTimeImmutable( '@' . $sec );
		}
		return $dt;
	}

	private function format_date( mixed $value ): string {
		$dt  = $this->to_date_time( $value );
		$out = $this->date_formatter->format( $dt );
		if ( false === $out ) {
			throw new JsError( 'Failed to format date', 'RangeError' );
		}
		return $out;
	}

	private function format_date_to_parts( mixed $value ): JsArray {
		$dt      = $this->to_date_time( $value );
		$plain   = $this->date_formatter->format( $dt );
		$pattern = $this->date_formatter->getPattern();
		if ( false === $plain ) {
			throw new JsError( 'Failed to format date', 'RangeError' );
		}
		if ( ! is_string( $pattern ) || '' === $pattern || str_contains( $plain, self::DATE_PART_START ) || str_contains( $plain, self::DATE_PART_END ) ) {
			return new JsArray( array( self::part( 'literal', $plain ) ) );
		}

		// Tokenize ICU date pattern into literal text and field runs, then wrap each field with sentinel delimiters.
		$wrapped     = '';
		$field_types = array();
		$in_quote    = false;
		$append_lit  = static function ( string $text ) use ( &$wrapped, &$in_quote ): void {
			if ( '' === $text ) {
				return;
			}
			if ( ! $in_quote ) {
				$wrapped .= "'";
				$in_quote = true;
			}
			$wrapped .= str_replace( "'", "''", $text );
		};

		$len = strlen( $pattern );
		$i   = 0;
		while ( $i < $len ) {
			$ch = $pattern[ $i ];
			if ( "'" === $ch ) {
				++$i;
				if ( $i < $len && "'" === $pattern[ $i ] ) {
					$append_lit( "'" );
					++$i;
					continue;
				}
				$lit = '';
				while ( $i < $len ) {
					if ( "'" === $pattern[ $i ] ) {
						if ( $i + 1 < $len && "'" === $pattern[ $i + 1 ] ) {
							$lit .= "'";
							$i   += 2;
							continue;
						}
						++$i;
						break;
					}
					$lit .= $pattern[ $i ];
					++$i;
				}
				$append_lit( $lit );
			} elseif ( ctype_alpha( $ch ) ) {
				$j = $i;
				while ( $j < $len && $pattern[ $j ] === $ch ) {
					++$j;
				}
				$token = substr( $pattern, $i, $j - $i );
				$i     = $j;
				$type  = self::date_field_type( $ch );

				$append_lit( self::DATE_PART_START );
				if ( $in_quote ) {
					$wrapped .= "'";
					$in_quote = false;
				}
				$wrapped      .= $token;
				$field_types[] = $type;
				$append_lit( self::DATE_PART_END );
			} else {
				$append_lit( $ch );
				++$i;
			}
		}
		if ( $in_quote ) {
			$wrapped .= "'";
		}

		$marked_fmt = new \IntlDateFormatter(
			$this->icu_locale,
			\IntlDateFormatter::NONE,
			\IntlDateFormatter::NONE,
			$this->date_tz,
			\IntlDateFormatter::TRADITIONAL,
			$wrapped
		);
		$marked     = $marked_fmt->format( $dt );
		if ( ! is_string( $marked ) || str_replace( array( self::DATE_PART_START, self::DATE_PART_END ), '', $marked ) !== $plain ) {
			return new JsArray( array( self::part( 'literal', $plain ) ) );
		}

		$parts       = array();
		$pos         = 0;
		$field_index = 0;
		$marked_len  = strlen( $marked );
		$start_len   = strlen( self::DATE_PART_START );
		$end_len     = strlen( self::DATE_PART_END );
		while ( $pos < $marked_len ) {
			$s = strpos( $marked, self::DATE_PART_START, $pos );
			if ( false === $s ) {
				$tail = substr( $marked, $pos );
				if ( '' !== $tail ) {
					$parts[] = self::part( 'literal', $tail );
				}
				break;
			}
			if ( $s > $pos ) {
				$parts[] = self::part( 'literal', substr( $marked, $pos, $s - $pos ) );
			}
			$e = strpos( $marked, self::DATE_PART_END, $s + $start_len );
			if ( false === $e ) {
				return new JsArray( array( self::part( 'literal', $plain ) ) );
			}
			$val = substr( $marked, $s + $start_len, $e - ( $s + $start_len ) );
			$t   = $field_types[ $field_index ] ?? 'literal';
			++$field_index;
			if ( '' !== $val ) {
				$parts[] = self::part( $t, $val );
			}
			$pos = $e + $end_len;
		}

		return new JsArray( $parts );
	}

	private static function date_field_type( string $letter ): string {
		return match ( $letter ) {
			'G'                     => 'era',
			'y', 'Y', 'u', 'U', 'r' => 'year',
			'M', 'L'                => 'month',
			'd'                     => 'day',
			'E', 'e', 'c'           => 'weekday',
			'a', 'b', 'B'           => 'dayPeriod',
			'h', 'H', 'k', 'K', 'j', 'J', 'C' => 'hour',
			'm'                     => 'minute',
			's'                     => 'second',
			'S'                     => 'fractionalSecond',
			'z', 'Z', 'O', 'v', 'V', 'X', 'x' => 'timeZoneName',
			default                 => 'literal',
		};
	}

	// ---------------------------------------------------------------- NumberFormat

	private static function create_number_format( mixed $locales, mixed $options ): self {
		$opts                               = self::read_options( $options );
		[$locale, $icu_locale, $u_keywords] = self::resolve_locale( 'NumberFormat', $locales, $opts );

		$style = isset( $opts['style'] ) && JsUndefined::Value !== $opts['style'] ? Js::str( $opts['style'] ) : 'decimal';
		if ( ! in_array( $style, array( 'decimal', 'percent', 'currency', 'unit' ), true ) ) {
			throw new JsError( "Invalid style option: $style", 'RangeError' );
		}

		$kept_u_ext = array();
		if ( isset( $opts['numberingSystem'] ) && JsUndefined::Value !== $opts['numberingSystem'] ) {
			$numbering  = strtolower( Js::str( $opts['numberingSystem'] ) );
			$icu_locale = self::with_unicode_ext( $icu_locale, 'numbers', $numbering );
			if ( isset( $u_keywords['nu'] ) && $u_keywords['nu'] === $numbering ) {
				$kept_u_ext['nu'] = $numbering;
			}
		} elseif ( isset( $u_keywords['nu'] ) ) {
			$numbering        = $u_keywords['nu'];
			$icu_locale       = self::with_unicode_ext( $icu_locale, 'numbers', $numbering );
			$kept_u_ext['nu'] = $numbering;
		} else {
			$numbering = self::default_numbering_system( $icu_locale );
		}
		$locale = self::attach_unicode_keywords( $locale, $kept_u_ext );

		$currency         = null;
		$currency_display = 'symbol';
		$currency_sign    = 'standard';
		$unit             = null;
		$unit_display     = 'short';

		if ( 'currency' === $style ) {
			if ( ! isset( $opts['currency'] ) || JsUndefined::Value === $opts['currency'] ) {
				throw new JsError( 'Currency code is required with currency style', 'TypeError' );
			}
			$currency = strtoupper( Js::str( $opts['currency'] ) );
			if ( preg_match( '/^[A-Z]{3}$/D', $currency ) !== 1 ) {
				throw new JsError( "Invalid currency code: $currency", 'RangeError' );
			}
			if ( isset( $opts['currencyDisplay'] ) && JsUndefined::Value !== $opts['currencyDisplay'] ) {
				$currency_display = Js::str( $opts['currencyDisplay'] );
				if ( ! in_array( $currency_display, array( 'symbol', 'narrowSymbol', 'code', 'name' ), true ) ) {
					throw new JsError( "Invalid currencyDisplay option: $currency_display", 'RangeError' );
				}
			}
			if ( isset( $opts['currencySign'] ) && JsUndefined::Value !== $opts['currencySign'] ) {
				$currency_sign = Js::str( $opts['currencySign'] );
				if ( ! in_array( $currency_sign, array( 'standard', 'accounting' ), true ) ) {
					throw new JsError( "Invalid currencySign option: $currency_sign", 'RangeError' );
				}
			}
		} elseif ( 'unit' === $style ) {
			if ( ! isset( $opts['unit'] ) || JsUndefined::Value === $opts['unit'] ) {
				throw new JsError( 'Unit is required with unit style', 'TypeError' );
			}
			$unit = Js::str( $opts['unit'] );
			if ( null === self::icu_unit_skeleton( $unit ) ) {
				throw new JsError( "Invalid unit argument for Intl.NumberFormat(): $unit", 'RangeError' );
			}
			if ( isset( $opts['unitDisplay'] ) && JsUndefined::Value !== $opts['unitDisplay'] ) {
				$unit_display = Js::str( $opts['unitDisplay'] );
				if ( ! in_array( $unit_display, array( 'short', 'long', 'narrow' ), true ) ) {
					throw new JsError( "Invalid unitDisplay option: $unit_display", 'RangeError' );
				}
			}
		}

		$notation = isset( $opts['notation'] ) && JsUndefined::Value !== $opts['notation'] ? Js::str( $opts['notation'] ) : 'standard';
		if ( ! in_array( $notation, array( 'standard', 'scientific', 'engineering', 'compact' ), true ) ) {
			throw new JsError( "Invalid notation option: $notation", 'RangeError' );
		}
		$compact_display = isset( $opts['compactDisplay'] ) && JsUndefined::Value !== $opts['compactDisplay'] ? Js::str( $opts['compactDisplay'] ) : 'short';
		if ( ! in_array( $compact_display, array( 'short', 'long' ), true ) ) {
			throw new JsError( "Invalid compactDisplay option: $compact_display", 'RangeError' );
		}

		$sign_display = isset( $opts['signDisplay'] ) && JsUndefined::Value !== $opts['signDisplay'] ? Js::str( $opts['signDisplay'] ) : 'auto';
		if ( ! in_array( $sign_display, array( 'auto', 'always', 'never', 'exceptZero', 'negative' ), true ) ) {
			throw new JsError( "Invalid signDisplay option: $sign_display", 'RangeError' );
		}

		$nf_style = match ( true ) {
			'scientific' === $notation || 'engineering' === $notation => \NumberFormatter::SCIENTIFIC,
			'currency' === $style && 'accounting' === $currency_sign  => \NumberFormatter::CURRENCY_ACCOUNTING,
			'currency' === $style                                     => \NumberFormatter::CURRENCY,
			'percent' === $style                                      => \NumberFormatter::PERCENT,
			default                                                   => \NumberFormatter::DECIMAL,
		};

		$nf = new \NumberFormatter( $icu_locale, $nf_style );
		$nf->setAttribute( \NumberFormatter::ROUNDING_MODE, \NumberFormatter::ROUND_HALFUP );
		if ( 'currency' === $style && null !== $currency ) {
			$nf->setTextAttribute( \NumberFormatter::CURRENCY_CODE, $currency );
		}

		$use_grouping = true;
		if ( array_key_exists( 'useGrouping', $opts ) && JsUndefined::Value !== $opts['useGrouping'] ) {
			$ug = $opts['useGrouping'];
			if ( false === $ug || 'never' === $ug ) {
				$use_grouping = false;
				$nf->setAttribute( \NumberFormatter::GROUPING_USED, 0 );
			}
		}

		$min_int = 1;
		if ( isset( $opts['minimumIntegerDigits'] ) && JsUndefined::Value !== $opts['minimumIntegerDigits'] ) {
			$min_int = self::digit_opt( $opts['minimumIntegerDigits'], 1, 21, 'minimumIntegerDigits' );
			$nf->setAttribute( \NumberFormatter::MIN_INTEGER_DIGITS, $min_int );
		}

		$has_sig = ( isset( $opts['minimumSignificantDigits'] ) && JsUndefined::Value !== $opts['minimumSignificantDigits'] )
			|| ( isset( $opts['maximumSignificantDigits'] ) && JsUndefined::Value !== $opts['maximumSignificantDigits'] );

		$min_frac      = null;
		$max_frac      = null;
		$min_sig       = null;
		$max_sig       = null;
		$explicit_frac = false;

		if ( $has_sig ) {
			$min_sig = isset( $opts['minimumSignificantDigits'] ) && JsUndefined::Value !== $opts['minimumSignificantDigits']
				? self::digit_opt( $opts['minimumSignificantDigits'], 1, 21, 'minimumSignificantDigits' )
				: 1;
			$max_sig = isset( $opts['maximumSignificantDigits'] ) && JsUndefined::Value !== $opts['maximumSignificantDigits']
				? self::digit_opt( $opts['maximumSignificantDigits'], $min_sig, 21, 'maximumSignificantDigits' )
				: 21;
			$nf->setAttribute( \NumberFormatter::SIGNIFICANT_DIGITS_USED, 1 );
			$nf->setAttribute( \NumberFormatter::MIN_SIGNIFICANT_DIGITS, $min_sig );
			$nf->setAttribute( \NumberFormatter::MAX_SIGNIFICANT_DIGITS, $max_sig );
		} else {
			$has_min = isset( $opts['minimumFractionDigits'] ) && JsUndefined::Value !== $opts['minimumFractionDigits'];
			$has_max = isset( $opts['maximumFractionDigits'] ) && JsUndefined::Value !== $opts['maximumFractionDigits'];
			if ( $has_min ) {
				$min_frac      = self::digit_opt( $opts['minimumFractionDigits'], 0, 20, 'minimumFractionDigits' );
				$explicit_frac = true;
			}
			if ( $has_max ) {
				$max_frac      = self::digit_opt( $opts['maximumFractionDigits'], 0, 20, 'maximumFractionDigits' );
				$explicit_frac = true;
			}
			if ( null !== $min_frac && null !== $max_frac && $min_frac > $max_frac ) {
				throw new JsError( 'minimumFractionDigits cannot exceed maximumFractionDigits', 'RangeError' );
			}
			if ( null !== $min_frac ) {
				$nf->setAttribute( \NumberFormatter::MIN_FRACTION_DIGITS, $min_frac );
				if ( null === $max_frac && $min_frac > $nf->getAttribute( \NumberFormatter::MAX_FRACTION_DIGITS ) ) {
					$nf->setAttribute( \NumberFormatter::MAX_FRACTION_DIGITS, $min_frac );
				}
			}
			if ( null !== $max_frac ) {
				$nf->setAttribute( \NumberFormatter::MAX_FRACTION_DIGITS, $max_frac );
				if ( null === $min_frac && $max_frac < $nf->getAttribute( \NumberFormatter::MIN_FRACTION_DIGITS ) ) {
					$nf->setAttribute( \NumberFormatter::MIN_FRACTION_DIGITS, $max_frac );
				}
			}
			$min_frac = (int) $nf->getAttribute( \NumberFormatter::MIN_FRACTION_DIGITS );
			$max_frac = (int) $nf->getAttribute( \NumberFormatter::MAX_FRACTION_DIGITS );
		}

		$resolved = array(
			'locale'               => $locale,
			'numberingSystem'      => $numbering,
			'style'                => $style,
			'minimumIntegerDigits' => $min_int,
			'useGrouping'          => $use_grouping,
			'notation'             => $notation,
			'signDisplay'          => $sign_display,
		);
		if ( 'currency' === $style ) {
			$resolved['currency']        = $currency;
			$resolved['currencyDisplay'] = $currency_display;
			$resolved['currencySign']    = $currency_sign;
		}
		if ( 'unit' === $style ) {
			$resolved['unit']        = $unit;
			$resolved['unitDisplay'] = $unit_display;
		}
		if ( 'compact' === $notation ) {
			$resolved['compactDisplay'] = $compact_display;
		}
		if ( $has_sig ) {
			$resolved['minimumSignificantDigits'] = $min_sig;
			$resolved['maximumSignificantDigits'] = $max_sig;
		} else {
			$resolved['minimumFractionDigits'] = $min_frac;
			$resolved['maximumFractionDigits'] = $max_frac;
		}

		$instance                   = new self( 'NumberFormat', $locale, $icu_locale, $resolved );
		$instance->number_formatter = $nf;
		$instance->number_style     = $style;
		$instance->currency         = $currency;
		$instance->currency_display = $currency_display;
		$instance->currency_sign    = $currency_sign;
		$instance->unit             = $unit;
		$instance->unit_display     = $unit_display;
		$instance->sign_display     = $sign_display;
		$instance->notation         = $notation;
		$instance->compact_display  = $compact_display;
		$instance->use_grouping     = $use_grouping;
		$instance->min_int          = $min_int;
		$instance->min_frac         = $min_frac ?? 0;
		$instance->max_frac         = $max_frac ?? 3;
		$instance->min_sig          = $min_sig;
		$instance->max_sig          = $max_sig;
		$instance->explicit_frac    = $explicit_frac;
		$instance->number_skeleton  = $instance->build_number_skeleton( $numbering );
		return $instance;
	}

	private static function icu_unit_skeleton( string $unit ): ?string {
		if ( isset( self::SANCTIONED_UNITS[ $unit ] ) ) {
			return 'measure-unit/' . self::SANCTIONED_UNITS[ $unit ];
		}
		if ( str_contains( $unit, '-per-' ) ) {
			$parts = explode( '-per-', $unit );
			if ( 2 === count( $parts ) && isset( self::SANCTIONED_UNITS[ $parts[0] ], self::SANCTIONED_UNITS[ $parts[1] ] ) ) {
				return 'measure-unit/' . self::SANCTIONED_UNITS[ $parts[0] ] . ' per-measure-unit/' . self::SANCTIONED_UNITS[ $parts[1] ];
			}
		}
		return null;
	}

	private function build_number_skeleton( string $numbering ): string {
		$tokens = array();

		if ( 'compact' === $this->notation ) {
			$tokens[] = 'long' === $this->compact_display ? 'compact-long' : 'compact-short';
		} elseif ( 'scientific' === $this->notation ) {
			$tokens[] = 'scientific';
		} elseif ( 'engineering' === $this->notation ) {
			$tokens[] = 'engineering';
		}

		if ( 'currency' === $this->number_style && null !== $this->currency ) {
			$tokens[] = 'currency/' . $this->currency;
			$width    = match ( $this->currency_display ) {
				'narrowSymbol' => 'unit-width-narrow',
				'code'         => 'unit-width-iso-code',
				'name'         => 'unit-width-full-name',
				default        => '',
			};
			if ( '' !== $width ) {
				$tokens[] = $width;
			}
		} elseif ( 'percent' === $this->number_style ) {
			$tokens[] = 'percent';
			$tokens[] = 'scale/100';
		} elseif ( 'unit' === $this->number_style && null !== $this->unit ) {
			$unit_skel = self::icu_unit_skeleton( $this->unit );
			if ( null !== $unit_skel ) {
				$tokens[] = $unit_skel;
				$tokens[] = match ( $this->unit_display ) {
					'long'   => 'unit-width-full-name',
					'narrow' => 'unit-width-narrow',
					default  => 'unit-width-short',
				};
			}
		}

		if ( ! $this->use_grouping ) {
			$tokens[] = 'group-off';
		}
		if ( $this->min_int > 1 ) {
			$tokens[] = 'integer-width/+' . str_repeat( '0', $this->min_int );
		}

		if ( null !== $this->min_sig && null !== $this->max_sig ) {
			$tokens[] = str_repeat( '@', $this->min_sig ) . str_repeat( '#', $this->max_sig - $this->min_sig );
		} elseif ( $this->explicit_frac || 'standard' === $this->notation ) {
			$tokens[] = '.' . str_repeat( '0', $this->min_frac ) . str_repeat( '#', max( 0, $this->max_frac - $this->min_frac ) );
		}

		$tokens[] = 'rounding-mode-half-up';

		if ( 'currency' === $this->number_style && 'accounting' === $this->currency_sign ) {
			$tokens[] = match ( $this->sign_display ) {
				'always'     => 'sign-accounting-always',
				'exceptZero' => 'sign-accounting-except-zero',
				'never'      => 'sign-never',
				'negative'   => 'sign-accounting-negative',
				default      => 'sign-accounting',
			};
		} else {
			$sign_tok = match ( $this->sign_display ) {
				'always'     => 'sign-always',
				'exceptZero' => 'sign-except-zero',
				'never'      => 'sign-never',
				'negative'   => 'sign-negative',
				default      => '',
			};
			if ( '' !== $sign_tok ) {
				$tokens[] = $sign_tok;
			}
		}

		if ( '' !== $numbering ) {
			$tokens[] = 'numbering-system/' . $numbering;
		}

		return implode( ' ', $tokens );
	}

	private function format_float_with_skeleton( float $num ): string {
		$out = \MessageFormatter::formatMessage( $this->icu_locale, '{0, number, ::' . $this->number_skeleton . '}', array( $num ) );
		if ( is_string( $out ) ) {
			return $out;
		}
		// Fallback to NumberFormatter if an older ICU rejects an option token.
		$fallback = null !== $this->currency && 'currency' === $this->number_style
			? $this->number_formatter->formatCurrency( $num, $this->currency )
			: $this->number_formatter->format( $num );
		if ( false === $fallback ) {
			throw new JsError( 'Failed to format number', 'RangeError' );
		}
		return $fallback;
	}

	private function format_number( mixed $value ): string {
		if ( $value instanceof JsBigInt ) {
			return $this->format_bigint( $value );
		}
		$n = (float) Js::toNumber( $value );
		if ( is_nan( $n ) ) {
			$nan_sym = $this->number_formatter->getSymbol( \NumberFormatter::NAN_SYMBOL );
			return '' !== $nan_sym ? $nan_sym : 'NaN';
		}
		return $this->format_float_with_skeleton( $n );
	}

	/** Format a BigInt without float precision loss. */
	private function format_bigint( JsBigInt $value ): string {
		$raw    = (string) $value;
		$is_neg = str_starts_with( $raw, '-' );
		$digits = ltrim( $raw, '-' );

		if ( 'compact' === $this->notation ) {
			// Compact notation displays a small number of significant digits; delegate scaling to ICU.
			$num = (float) $raw;
			if ( is_finite( $num ) ) {
				return $this->format_float_with_skeleton( $num );
			}
		}

		if ( 'scientific' === $this->notation || 'engineering' === $this->notation ) {
			return $this->format_bigint_scientific( $digits, $is_neg );
		}

		if ( 'percent' === $this->number_style && '0' !== $digits ) {
			$digits .= '00';
		}

		$int_digits  = $digits;
		$frac_digits = '';

		if ( null !== $this->min_sig && null !== $this->max_sig ) {
			[$int_digits, $frac_digits] = self::round_decimal_sig( $digits, $this->min_sig, $this->max_sig );
		} elseif ( $this->min_frac > 0 ) {
			$frac_digits = str_repeat( '0', $this->min_frac );
		}

		if ( strlen( $int_digits ) < $this->min_int ) {
			$int_digits = str_pad( $int_digits, $this->min_int, '0', STR_PAD_LEFT );
		}

		$core = $this->localize_decimal_core( $int_digits, $frac_digits );

		// Obtain exact locale prefix/suffix (sign, currency, percent, unit) via an equivalent small probe.
		if ( '0' === $digits ) {
			$probe = 0.0;
		} elseif ( '1' === $digits ) {
			$probe = $is_neg ? -1.0 : 1.0;
		} else {
			$tail  = (int) substr( $digits, -2 );
			$mag   = 0 === $tail ? 100.0 : ( 1 === $tail ? 21.0 : (float) $tail );
			$probe = $is_neg ? -$mag : $mag;
		}
		$sample            = $this->format_float_with_skeleton( $probe );
		[$prefix, $suffix] = $this->extract_affixes_from_sample( $sample );
		return $prefix . $core . $suffix;
	}

	/** Format a BigInt in exact scientific or engineering notation without double overflow/rounding loss. */
	private function format_bigint_scientific( string $digits, bool $is_neg ): string {
		if ( '0' === $digits ) {
			return $this->format_float_with_skeleton( 0.0 );
		}
		$exp = strlen( $digits ) - 1;
		if ( 'engineering' === $this->notation ) {
			$rem     = $exp % 3;
			$exp    -= $rem;
			$int_len = 1 + $rem;
		} else {
			$int_len = 1;
		}

		if ( null !== $this->min_sig && null !== $this->max_sig ) {
			$max_digits = $this->max_sig;
			$min_digits = $this->min_sig;
		} else {
			$max_digits = $int_len + $this->max_frac;
			$min_digits = $int_len + $this->min_frac;
		}

		$rounded = self::round_digit_string( $digits, $max_digits );
		if ( strlen( $rounded ) > strlen( $digits ) ) {
			if ( 'engineering' === $this->notation ) {
				++$int_len;
				if ( $int_len > 3 ) {
					$int_len = 1;
					$exp    += 3;
				}
			} else {
				++$exp;
			}
		}

		$int_part  = substr( $rounded, 0, $int_len );
		$frac_part = substr( $rounded, $int_len );
		$min_frac  = max( 0, $min_digits - $int_len );
		$frac_part = rtrim( $frac_part, '0' );
		if ( strlen( $frac_part ) < $min_frac ) {
			$frac_part = str_pad( $frac_part, $min_frac, '0' );
		}

		$exp_sym = $this->number_formatter->getSymbol( \NumberFormatter::EXPONENTIAL_SYMBOL );
		$exp_sym = '' !== $exp_sym ? $exp_sym : 'E';
		$core    = $this->localize_decimal_core( $int_part, $frac_part, false )
			. $exp_sym
			. $this->localize_digits( (string) $exp );

		$probe             = $is_neg ? -2.0 : 2.0;
		$sample            = $this->format_float_with_skeleton( $probe );
		[$prefix, $suffix] = $this->extract_affixes_from_sample( $sample );
		return $prefix . $core . $suffix;
	}

	/**
	 * Round a positive integer digit string to significant-digit bounds.
	 *
	 * @return array{string, string} [int_digits, frac_digits]
	 */
	private static function round_decimal_sig( string $digits, int $min_sig, int $max_sig ): array {
		if ( '0' === $digits ) {
			$frac = $min_sig > 1 ? str_repeat( '0', $min_sig - 1 ) : '';
			return array( '0', $frac );
		}
		$len = strlen( $digits );
		if ( $len > $max_sig ) {
			$head = self::round_digit_string( $digits, $max_sig );
			$int  = $head . str_repeat( '0', max( 0, $len - $max_sig ) );
			return array( $int, '' );
		}
		$frac = $len < $min_sig ? str_repeat( '0', $min_sig - $len ) : '';
		return array( $digits, $frac );
	}

	/** Round an unsigned ASCII digit string to at most `$keep` leading significant digits (half-up). */
	private static function round_digit_string( string $digits, int $keep ): string {
		$len = strlen( $digits );
		if ( $keep >= $len ) {
			return $digits;
		}
		$prefix = substr( $digits, 0, $keep );
		$next   = (int) $digits[ $keep ];
		if ( $next < 5 ) {
			return $prefix;
		}
		$chars = str_split( $prefix );
		$carry = 1;
		for ( $i = count( $chars ) - 1; $i >= 0 && $carry > 0; $i-- ) {
			$d           = (int) $chars[ $i ] + $carry;
			$chars[ $i ] = (string) ( $d % 10 );
			$carry       = intdiv( $d, 10 );
		}
		$out = implode( '', $chars );
		if ( $carry > 0 ) {
			$out = '1' . $out;
		}
		return $out;
	}

	private function localize_decimal_core( string $int_digits, string $frac_digits, bool $allow_grouping = true ): string {
		$grp_sep = $this->grouping_separator();
		$dec_sep = $this->decimal_separator();

		if ( $allow_grouping && $this->use_grouping && '' !== $grp_sep ) {
			$primary   = (int) $this->number_formatter->getAttribute( \NumberFormatter::GROUPING_SIZE );
			$secondary = (int) $this->number_formatter->getAttribute( \NumberFormatter::SECONDARY_GROUPING_SIZE );
			if ( $primary <= 0 ) {
				$primary = 3;
			}
			if ( $secondary <= 0 ) {
				$secondary = $primary;
			}
			if ( strlen( $int_digits ) > $primary ) {
				$chunks = array();
				$end    = strlen( $int_digits );
				$size   = $primary;
				while ( $end > 0 ) {
					$start    = max( 0, $end - $size );
					$chunks[] = substr( $int_digits, $start, $end - $start );
					$end      = $start;
					$size     = $secondary;
				}
				$int_formatted = implode( $grp_sep, array_reverse( $chunks ) );
			} else {
				$int_formatted = $int_digits;
			}
		} else {
			$int_formatted = $int_digits;
		}

		$out = $this->localize_digits( $int_formatted );
		if ( '' !== $frac_digits ) {
			$out .= $dec_sep . $this->localize_digits( $frac_digits );
		}
		return $out;
	}

	private function localize_digits( string $ascii ): string {
		$zero = $this->number_formatter->getSymbol( \NumberFormatter::ZERO_DIGIT_SYMBOL );
		if ( '' === $zero || '0' === $zero ) {
			return $ascii;
		}
		$base = mb_ord( $zero, 'UTF-8' );
		if ( false === $base ) {
			return $ascii;
		}
		$map = array();
		for ( $d = 0; $d <= 9; $d++ ) {
			$map[ (string) $d ] = mb_chr( $base + $d, 'UTF-8' );
		}
		return strtr( $ascii, $map );
	}

	private function digit_char_class(): string {
		$zero = $this->number_formatter->getSymbol( \NumberFormatter::ZERO_DIGIT_SYMBOL );
		if ( '' === $zero || '0' === $zero ) {
			return '[0-9]';
		}
		$base = mb_ord( $zero, 'UTF-8' );
		if ( false === $base ) {
			return '[0-9]';
		}
		return sprintf( '[\x{%X}-\x{%X}]', $base, $base + 9 );
	}

	private function decimal_separator(): string {
		if ( 'currency' === $this->number_style ) {
			$mon = $this->number_formatter->getSymbol( \NumberFormatter::MONETARY_SEPARATOR_SYMBOL );
			if ( '' !== $mon ) {
				return $mon;
			}
		}
		return $this->number_formatter->getSymbol( \NumberFormatter::DECIMAL_SEPARATOR_SYMBOL );
	}

	private function grouping_separator(): string {
		if ( 'currency' === $this->number_style ) {
			$mon = $this->number_formatter->getSymbol( \NumberFormatter::MONETARY_GROUPING_SEPARATOR_SYMBOL );
			if ( '' !== $mon ) {
				return $mon;
			}
		}
		return $this->number_formatter->getSymbol( \NumberFormatter::GROUPING_SEPARATOR_SYMBOL );
	}

	/** @return array{string, string} [prefix, suffix] surrounding the numeric core in a sample string */
	private function extract_affixes_from_sample( string $sample ): array {
		$core_match = $this->match_number_core( $sample );
		if ( null === $core_match ) {
			return array( '', '' );
		}
		return array(
			substr( $sample, 0, $core_match['offset'] ),
			substr( $sample, $core_match['offset'] + strlen( $core_match['full'] ) ),
		);
	}

	/**
	 * Locate the formatted numeric core (integer, optional fraction, optional exponent).
	 *
	 * @return ?array{offset: int, full: string, int: string, frac: string, exp_sep: string, exp_sign: string, exp_int: string}
	 */
	private function match_number_core( string $formatted ): ?array {
		$d       = $this->digit_char_class();
		$grp_sep = $this->use_grouping ? $this->grouping_separator() : '';
		$dec_sep = $this->decimal_separator();
		$int_pat = '' !== $grp_sep
			? $d . '+(?:' . preg_quote( $grp_sep, '/' ) . $d . '+)*'
			: $d . '+';
		$dec_pat = '' !== $dec_sep
			? '(?:' . preg_quote( $dec_sep, '/' ) . '(' . $d . '+))?'
			: '()';

		$exp_pat = '()()()';
		if ( 'scientific' === $this->notation || 'engineering' === $this->notation ) {
			$exp_sym   = $this->number_formatter->getSymbol( \NumberFormatter::EXPONENTIAL_SYMBOL );
			$exp_sym   = '' !== $exp_sym ? $exp_sym : 'E';
			$minus_sym = $this->clean_sign_symbol( $this->number_formatter->getSymbol( \NumberFormatter::MINUS_SIGN_SYMBOL ), '-' );
			$plus_sym  = $this->clean_sign_symbol( $this->number_formatter->getSymbol( \NumberFormatter::PLUS_SIGN_SYMBOL ), '+' );
			$sign_alts = array_unique( array( preg_quote( $minus_sym, '/' ), preg_quote( $plus_sym, '/' ), '-', '\\+', "\u{2212}" ) );
			$exp_pat   = '(?:(' . preg_quote( $exp_sym, '/' ) . ')(' . implode( '|', $sign_alts ) . ')?(' . $d . '+))?';
		}

		$regex = '/(' . $int_pat . ')' . $dec_pat . $exp_pat . '/u';
		if ( preg_match( $regex, $formatted, $m, PREG_OFFSET_CAPTURE ) !== 1 ) {
			return null;
		}
		return array(
			'offset'   => (int) $m[0][1],
			'full'     => $m[0][0],
			'int'      => $m[1][0],
			'frac'     => $m[2][0] ?? '',
			'exp_sep'  => $m[3][0] ?? '',
			'exp_sign' => $m[4][0] ?? '',
			'exp_int'  => $m[5][0] ?? '',
		);
	}

	private function clean_sign_symbol( string $sym, string $fallback ): string {
		$clean = preg_replace( '/[\x{200E}\x{200F}\x{061C}]/u', '', $sym ) ?? $sym;
		return '' !== $clean ? $clean : $fallback;
	}

	private function format_number_to_parts( mixed $value ): JsArray {
		if ( ! ( $value instanceof JsBigInt ) ) {
			$n = (float) Js::toNumber( $value );
			if ( is_nan( $n ) ) {
				$nan_sym = $this->number_formatter->getSymbol( \NumberFormatter::NAN_SYMBOL );
				return new JsArray( array( self::part( 'nan', '' !== $nan_sym ? $nan_sym : 'NaN' ) ) );
			}
			if ( is_infinite( $n ) ) {
				$inf_sym = $this->number_formatter->getSymbol( \NumberFormatter::INFINITY_SYMBOL );
				$parts   = array();
				if ( $n < 0.0 && 'never' !== $this->sign_display ) {
					$parts[] = self::part( 'minusSign', '-' );
				} elseif ( $n > 0.0 && ( 'always' === $this->sign_display || 'exceptZero' === $this->sign_display ) ) {
					$parts[] = self::part( 'plusSign', '+' );
				}
				$parts[] = self::part( 'infinity', '' !== $inf_sym ? $inf_sym : "\u{221E}" );
				return new JsArray( $parts );
			}
		}

		$formatted = $this->format_number( $value );
		$core      = $this->match_number_core( $formatted );
		if ( null === $core ) {
			return new JsArray( array( self::part( 'literal', $formatted ) ) );
		}

		$prefix = substr( $formatted, 0, $core['offset'] );
		$suffix = substr( $formatted, $core['offset'] + strlen( $core['full'] ) );

		$compact_token = '';
		if ( 'compact' === $this->notation && 'decimal' !== $this->number_style ) {
			$compact_token = $this->probe_compact_token( $value );
		}

		$parts = array();
		$this->push_affix_parts( $parts, $prefix, $compact_token, true );

		// Integer (with optional grouping).
		$grp_sep = $this->use_grouping ? $this->grouping_separator() : '';
		if ( '' !== $grp_sep && str_contains( $core['int'], $grp_sep ) ) {
			$chunks = explode( $grp_sep, $core['int'] );
			foreach ( $chunks as $idx => $chunk ) {
				if ( $idx > 0 ) {
					$parts[] = self::part( 'group', $grp_sep );
				}
				if ( '' !== $chunk ) {
					$parts[] = self::part( 'integer', $chunk );
				}
			}
		} elseif ( '' !== $core['int'] ) {
			$parts[] = self::part( 'integer', $core['int'] );
		}

		// Decimal + fraction.
		if ( '' !== $core['frac'] ) {
			$parts[] = self::part( 'decimal', $this->decimal_separator() );
			$parts[] = self::part( 'fraction', $core['frac'] );
		}

		// Exponent.
		if ( '' !== $core['exp_sep'] ) {
			$parts[] = self::part( 'exponentSeparator', $core['exp_sep'] );
			if ( '' !== $core['exp_sign'] ) {
				$minus_sym = $this->clean_sign_symbol( $this->number_formatter->getSymbol( \NumberFormatter::MINUS_SIGN_SYMBOL ), '-' );
				$is_minus  = $core['exp_sign'] === $minus_sym || '-' === $core['exp_sign'] || "\u{2212}" === $core['exp_sign'];
				$parts[]   = self::part( $is_minus ? 'exponentMinusSign' : 'exponentPlusSign', $core['exp_sign'] );
			}
			if ( '' !== $core['exp_int'] ) {
				$parts[] = self::part( 'exponentInteger', $core['exp_int'] );
			}
		}

		$this->push_affix_parts( $parts, $suffix, $compact_token, false );
		return new JsArray( $parts );
	}

	private function probe_compact_token( mixed $value ): string {
		$n = $value instanceof JsBigInt ? (float) (string) $value : (float) Js::toNumber( $value );
		if ( ! is_finite( $n ) ) {
			return '';
		}
		$skel   = 'long' === $this->compact_display ? 'compact-long' : 'compact-short';
		$sample = \MessageFormatter::formatMessage( $this->icu_locale, '{0, number, ::' . $skel . '}', array( abs( $n ) ) );
		if ( ! is_string( $sample ) ) {
			return '';
		}
		$core = $this->match_number_core( $sample );
		if ( null === $core ) {
			return '';
		}
		$tail = trim( substr( $sample, $core['offset'] + strlen( $core['full'] ) ), " \t\u{00A0}\u{202F}" );
		return $tail;
	}

	/**
	 * Partition a leading or trailing number affix into typed parts (sign, currency, percentSign, unit, compact, literal).
	 *
	 * @param list<JsObject> $parts
	 */
	private function push_affix_parts( array &$parts, string $affix, string $compact_token, bool $is_prefix ): void {
		if ( '' === $affix ) {
			return;
		}
		$minus_sym = $this->clean_sign_symbol( $this->number_formatter->getSymbol( \NumberFormatter::MINUS_SIGN_SYMBOL ), '-' );
		$plus_sym  = $this->clean_sign_symbol( $this->number_formatter->getSymbol( \NumberFormatter::PLUS_SIGN_SYMBOL ), '+' );
		$pct_sym   = $this->clean_sign_symbol( $this->number_formatter->getSymbol( \NumberFormatter::PERCENT_SYMBOL ), '%' );

		// Determine what non-punctuation/non-sign label represents in this affix.
		$semantic_type = match ( true ) {
			'currency' === $this->number_style                                    => 'currency',
			'percent' === $this->number_style                                     => 'percentSign',
			'unit' === $this->number_style                                        => 'unit',
			'compact' === $this->notation && ! $is_prefix                         => 'compact',
			default                                                               => 'literal',
		};

		// For combined compact + currency/unit, separate the compact suffix from currency/unit text.
		if ( ! $is_prefix && '' !== $compact_token && ( 'currency' === $this->number_style || 'unit' === $this->number_style ) ) {
			$cpos = strpos( $affix, $compact_token );
			if ( false !== $cpos ) {
				$before = substr( $affix, 0, $cpos );
				$after  = substr( $affix, $cpos + strlen( $compact_token ) );
				$this->push_affix_parts( $parts, $before, '', false );
				$parts[] = self::part( 'compact', $compact_token );
				$this->push_affix_parts( $parts, $after, '', false );
				return;
			}
		}

		// Tokenize into spaces/bidi marks, parentheses (accounting), signs, percent sign, and label text.
		$specials = array(
			'('        => 'literal',
			')'        => 'literal',
			$minus_sym => 'minusSign',
			'-'        => 'minusSign',
			"\u{2212}" => 'minusSign',
			$plus_sym  => 'plusSign',
			'+'        => 'plusSign',
		);
		if ( 'percent' === $this->number_style ) {
			$specials[ $pct_sym ] = 'percentSign';
			$specials['%']        = 'percentSign';
		}

		// Build a single UTF-8 regex that separates whitespace/bidi, special symbols, and semantic label spans.
		$lit_ws   = '[\s\x{00A0}\x{202F}\x{200E}\x{200F}\x{061C}]+';
		$sym_alts = array();
		foreach ( array_keys( $specials ) as $tok ) {
			if ( '' !== $tok ) {
				$sym_alts[] = preg_quote( $tok, '/' );
			}
		}
		usort( $sym_alts, static fn ( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		$pattern = '/(' . $lit_ws . '|' . implode( '|', $sym_alts ) . ')/u';
		$pieces  = preg_split( $pattern, $affix, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $pieces ) ) {
			$parts[] = self::part( $semantic_type, $affix );
			return;
		}

		// Merge internal spaces inside multi-word labels (e.g. "US dollars", "meters per second") while keeping outer spaces as literal.
		$tokens = array();
		foreach ( $pieces as $piece ) {
			if ( isset( $specials[ $piece ] ) ) {
				$tokens[] = array( $specials[ $piece ], $piece );
			} elseif ( preg_match( '/^' . $lit_ws . '$/u', $piece ) === 1 ) {
				$tokens[] = array( 'ws', $piece );
			} else {
				$tokens[] = array( $semantic_type, $piece );
			}
		}

		$merged = array();
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			[$t, $v] = $tokens[ $i ];
			if ( 'ws' === $t ) {
				if ( array() !== $merged
					&& $merged[ count( $merged ) - 1 ][0] === $semantic_type
					&& 'literal' !== $semantic_type
					&& $i + 1 < $count
					&& $tokens[ $i + 1 ][0] === $semantic_type ) {
					$merged[ count( $merged ) - 1 ][1] .= $v . $tokens[ $i + 1 ][1];
					++$i;
					continue;
				}
				$t = 'literal';
			}
			$merged[] = array( $t, $v );
		}

		foreach ( $merged as [$t, $v] ) {
			$parts[] = self::part( $t, $v );
		}
	}

	private static function part( string $type, string $value ): JsObject {
		return new JsObject(
			array(
				'type'  => $type,
				'value' => $value,
			)
		);
	}

	// ---------------------------------------------------------------- Collator

	private static function create_collator( mixed $locales, mixed $options ): self {
		$opts                               = self::read_options( $options );
		[$locale, $icu_locale, $u_keywords] = self::resolve_locale( 'Collator', $locales, $opts );

		$usage = isset( $opts['usage'] ) && JsUndefined::Value !== $opts['usage'] ? Js::str( $opts['usage'] ) : 'sort';
		if ( ! in_array( $usage, array( 'sort', 'search' ), true ) ) {
			throw new JsError( "Invalid usage option: $usage", 'RangeError' );
		}
		$sensitivity = isset( $opts['sensitivity'] ) && JsUndefined::Value !== $opts['sensitivity'] ? Js::str( $opts['sensitivity'] ) : 'variant';
		if ( ! in_array( $sensitivity, array( 'base', 'accent', 'case', 'variant' ), true ) ) {
			throw new JsError( "Invalid sensitivity option: $sensitivity", 'RangeError' );
		}
		$ignore_punct = isset( $opts['ignorePunctuation'] ) && JsUndefined::Value !== $opts['ignorePunctuation'] && Js::truthy( $opts['ignorePunctuation'] );

		$kept_u_ext = array();
		if ( isset( $opts['numeric'] ) && JsUndefined::Value !== $opts['numeric'] ) {
			$numeric = Js::truthy( $opts['numeric'] );
		} elseif ( isset( $u_keywords['kn'] ) ) {
			$numeric          = 'false' !== $u_keywords['kn'];
			$kept_u_ext['kn'] = $numeric ? 'true' : 'false';
		} else {
			$numeric = false;
		}

		if ( isset( $opts['caseFirst'] ) && JsUndefined::Value !== $opts['caseFirst'] ) {
			$case_first = Js::str( $opts['caseFirst'] );
		} elseif ( isset( $u_keywords['kf'] ) && in_array( $u_keywords['kf'], array( 'upper', 'lower', 'false' ), true ) ) {
			$case_first       = $u_keywords['kf'];
			$kept_u_ext['kf'] = $case_first;
		} else {
			$case_first = 'false';
		}
		if ( ! in_array( $case_first, array( 'upper', 'lower', 'false' ), true ) ) {
			throw new JsError( "Invalid caseFirst option: $case_first", 'RangeError' );
		}

		// ECMA-402: usage 'search' selects ICU search collation tailoring; 'sort' preserves selected sort collation.
		if ( 'search' === $usage ) {
			$collation  = 'default';
			$icu_locale = self::with_unicode_ext( $icu_locale, 'collation', 'search' );
		} else {
			if ( isset( $opts['collation'] ) && JsUndefined::Value !== $opts['collation'] ) {
				$collation = strtolower( Js::str( $opts['collation'] ) );
				if ( 'search' === $collation || 'standard' === $collation ) {
					$collation = 'default';
				}
			} elseif ( isset( $u_keywords['co'] ) && ! in_array( $u_keywords['co'], array( 'search', 'standard' ), true ) ) {
				$collation        = $u_keywords['co'];
				$kept_u_ext['co'] = $collation;
			} else {
				$collation = 'default';
			}
			if ( 'default' !== $collation ) {
				$icu_locale = self::with_unicode_ext( $icu_locale, 'collation', $collation );
			}
		}

		$locale = self::attach_unicode_keywords( $locale, $kept_u_ext );

		$col = new \Collator( $icu_locale );
		match ( $sensitivity ) {
			'base'    => $col->setStrength( \Collator::PRIMARY ),
			'accent'  => $col->setStrength( \Collator::SECONDARY ),
			'case'    => ( static function ( \Collator $c ): void {
				$c->setStrength( \Collator::PRIMARY );
				$c->setAttribute( \Collator::CASE_LEVEL, \Collator::ON );
			} )( $col ),
			'variant' => $col->setStrength( \Collator::TERTIARY ),
		};
		if ( $ignore_punct ) {
			$col->setAttribute( \Collator::ALTERNATE_HANDLING, \Collator::SHIFTED );
		}
		if ( $numeric ) {
			$col->setAttribute( \Collator::NUMERIC_COLLATION, \Collator::ON );
		}
		if ( 'upper' === $case_first ) {
			$col->setAttribute( \Collator::CASE_FIRST, \Collator::UPPER_FIRST );
		} elseif ( 'lower' === $case_first ) {
			$col->setAttribute( \Collator::CASE_FIRST, \Collator::LOWER_FIRST );
		}

		$resolved = array(
			'locale'            => $locale,
			'usage'             => $usage,
			'sensitivity'       => $sensitivity,
			'ignorePunctuation' => $ignore_punct,
			'collation'         => $collation,
			'numeric'           => $numeric,
			'caseFirst'         => $case_first,
		);

		$instance           = new self( 'Collator', $locale, $icu_locale, $resolved );
		$instance->collator = $col;
		return $instance;
	}

	// ---------------------------------------------------------------- PluralRules

	private static function create_plural_rules( mixed $locales, mixed $options ): self {
		$opts                  = self::read_options( $options );
		[$locale, $icu_locale] = self::resolve_locale( 'PluralRules', $locales, $opts );

		$type = isset( $opts['type'] ) && JsUndefined::Value !== $opts['type'] ? Js::str( $opts['type'] ) : 'cardinal';
		if ( ! in_array( $type, array( 'cardinal', 'ordinal' ), true ) ) {
			throw new JsError( "Invalid type option: $type", 'RangeError' );
		}

		$min_int = isset( $opts['minimumIntegerDigits'] ) && JsUndefined::Value !== $opts['minimumIntegerDigits']
			? self::digit_opt( $opts['minimumIntegerDigits'], 1, 21, 'minimumIntegerDigits' )
			: 1;

		$has_sig = ( isset( $opts['minimumSignificantDigits'] ) && JsUndefined::Value !== $opts['minimumSignificantDigits'] )
			|| ( isset( $opts['maximumSignificantDigits'] ) && JsUndefined::Value !== $opts['maximumSignificantDigits'] );

		$min_frac = 0;
		$max_frac = 3;
		$min_sig  = null;
		$max_sig  = null;

		$resolved = array(
			'locale'               => $locale,
			'type'                 => $type,
			'minimumIntegerDigits' => $min_int,
		);

		if ( $has_sig ) {
			$min_sig                              = isset( $opts['minimumSignificantDigits'] ) && JsUndefined::Value !== $opts['minimumSignificantDigits']
				? self::digit_opt( $opts['minimumSignificantDigits'], 1, 21, 'minimumSignificantDigits' )
				: 1;
			$max_sig                              = isset( $opts['maximumSignificantDigits'] ) && JsUndefined::Value !== $opts['maximumSignificantDigits']
				? self::digit_opt( $opts['maximumSignificantDigits'], $min_sig, 21, 'maximumSignificantDigits' )
				: 21;
			$resolved['minimumSignificantDigits'] = $min_sig;
			$resolved['maximumSignificantDigits'] = $max_sig;
		} else {
			$min_frac                          = isset( $opts['minimumFractionDigits'] ) && JsUndefined::Value !== $opts['minimumFractionDigits']
				? self::digit_opt( $opts['minimumFractionDigits'], 0, 20, 'minimumFractionDigits' )
				: 0;
			$max_frac                          = isset( $opts['maximumFractionDigits'] ) && JsUndefined::Value !== $opts['maximumFractionDigits']
				? self::digit_opt( $opts['maximumFractionDigits'], $min_frac, 20, 'maximumFractionDigits' )
				: max( $min_frac, 3 );
			$resolved['minimumFractionDigits'] = $min_frac;
			$resolved['maximumFractionDigits'] = $max_frac;
		}

		$rules = self::load_cldr_plural_rules( $icu_locale, $type );
		$order = array( 'zero', 'one', 'two', 'few', 'many', 'other' );
		$cats  = array();
		foreach ( $order as $cat ) {
			if ( 'other' === $cat || isset( $rules[ $cat ] ) ) {
				$cats[] = $cat;
			}
		}
		$resolved['pluralCategories'] = $cats;

		$instance               = new self( 'PluralRules', $locale, $icu_locale, $resolved );
		$instance->plural_type  = $type;
		$instance->min_int      = $min_int;
		$instance->min_frac     = $min_frac;
		$instance->max_frac     = $max_frac;
		$instance->min_sig      = $min_sig;
		$instance->max_sig      = $max_sig;
		$instance->plural_rules = $rules;
		return $instance;
	}

	/**
	 * Load CLDR plural rules for `$icu_locale` and `$type` (`cardinal` | `ordinal`) from ICU's `plurals` bundle.
	 *
	 * @return array<string, string> category => CLDR condition expression (excluding `other`)
	 */
	private static function load_cldr_plural_rules( string $icu_locale, string $type ): array {
		static $cache = array();
		$key          = $icu_locale . '|' . $type;
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		$rb = \ResourceBundle::create( 'plurals', 'ICUDATA', false );
		if ( null === $rb ) {
			$cache[ $key ] = array();
			return array();
		}
		$map_key = 'ordinal' === $type ? 'locales_ordinals' : 'locales';
		$locales = $rb->get( $map_key );
		$rules   = $rb->get( 'rules' );
		if ( null === $locales || null === $rules ) {
			$cache[ $key ] = array();
			return array();
		}

		$base   = explode( '@', $icu_locale, 2 )[0];
		$set_id = null;
		$cand   = $base;
		while ( '' !== $cand ) {
			$found = $locales->get( $cand );
			if ( is_string( $found ) && '' !== $found ) {
				$set_id = $found;
				break;
			}
			$pos  = strrpos( $cand, '_' );
			$cand = false === $pos ? '' : substr( $cand, 0, $pos );
		}
		if ( null === $set_id ) {
			$root   = $locales->get( 'root' );
			$set_id = is_string( $root ) ? $root : null;
		}
		if ( null === $set_id ) {
			$cache[ $key ] = array();
			return array();
		}

		$rule_set = $rules->get( $set_id );
		if ( ! $rule_set instanceof \ResourceBundle ) {
			$cache[ $key ] = array();
			return array();
		}
		$order = array( 'zero', 'one', 'two', 'few', 'many' );
		$out   = array();
		foreach ( $order as $cat ) {
			$expr = $rule_set->get( $cat );
			if ( is_string( $expr ) ) {
				$cond = trim( explode( '@', $expr, 2 )[0] );
				if ( '' !== $cond ) {
					$out[ $cat ] = $cond;
				}
			}
		}
		$cache[ $key ] = $out;
		return $out;
	}

	/** Format a non-negative finite number into canonical ASCII decimal form honoring PluralRules digit options. */
	private function format_plural_decimal( float $abs ): string {
		$tokens = array( 'group-off', 'rounding-mode-half-up', 'numbering-system/latn' );
		if ( $this->min_int > 1 ) {
			$tokens[] = 'integer-width/+' . str_repeat( '0', $this->min_int );
		}
		if ( null !== $this->min_sig && null !== $this->max_sig ) {
			$tokens[] = str_repeat( '@', $this->min_sig ) . str_repeat( '#', $this->max_sig - $this->min_sig );
		} else {
			$tokens[] = '.' . str_repeat( '0', $this->min_frac ) . str_repeat( '#', max( 0, $this->max_frac - $this->min_frac ) );
		}
		$out = \MessageFormatter::formatMessage( 'en_US', '{0, number, ::' . implode( ' ', $tokens ) . '}', array( $abs ) );
		if ( is_string( $out ) && '' !== $out ) {
			return $out;
		}
		return number_format( $abs, $this->min_frac, '.', '' );
	}

	/**
	 * Compute UTS #35 §5.1.1 plural operands (`n`, `i`, `v`, `w`, `f`, `t`, `c`, `e`) from a formatted decimal string.
	 *
	 * @return array{n: float, i: int, v: int, w: int, f: int, t: int, c: int, e: int, has_nonzero_frac: bool}
	 */
	private static function plural_operands_from_decimal( string $dec ): array {
		$parts    = explode( '.', $dec, 2 );
		$int_str  = ltrim( $parts[0], '+' );
		$frac_str = $parts[1] ?? '';
		$trimmed  = rtrim( $frac_str, '0' );
		return array(
			'n'                => (float) $dec,
			'i'                => (int) $int_str,
			'v'                => strlen( $frac_str ),
			'w'                => strlen( $trimmed ),
			'f'                => '' === $frac_str ? 0 : (int) $frac_str,
			't'                => '' === $trimmed ? 0 : (int) $trimmed,
			'c'                => 0,
			'e'                => 0,
			'has_nonzero_frac' => '' !== $trimmed,
		);
	}

	/**
	 * Evaluate a CLDR plural rule condition expression against computed operands.
	 *
	 * @param array{n: float, i: int, v: int, w: int, f: int, t: int, c: int, e: int, has_nonzero_frac: bool} $ops
	 */
	private static function eval_plural_rule( string $rule, array $ops ): bool {
		foreach ( explode( ' or ', $rule ) as $or_branch ) {
			$all_true = true;
			foreach ( explode( ' and ', trim( $or_branch ) ) as $rel ) {
				if ( ! self::eval_plural_relation( trim( $rel ), $ops ) ) {
					$all_true = false;
					break;
				}
			}
			if ( $all_true ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array{n: float, i: int, v: int, w: int, f: int, t: int, c: int, e: int, has_nonzero_frac: bool} $ops
	 */
	private static function eval_plural_relation( string $rel, array $ops ): bool {
		if ( preg_match( '/^([nivwftce])(?:\s*%\s*(\d+))?\s*(!?=)\s*(.+)$/D', $rel, $m ) !== 1 ) {
			return false;
		}
		$op_name = $m[1];
		$mod     = '' !== $m[2] ? (int) $m[2] : null;
		$negate  = '!=' === $m[3];
		$ranges  = explode( ',', $m[4] );

		$is_n = 'n' === $op_name;
		if ( $is_n && $ops['has_nonzero_frac'] ) {
			// Per UTS #35, non-integer `n` never matches an integer value/range in `=` relations.
			return $negate;
		}

		$val = $is_n ? (int) $ops['i'] : (int) $ops[ $op_name ];
		if ( null !== $mod && $mod > 0 ) {
			$val %= $mod;
		}

		$matched = false;
		foreach ( $ranges as $item ) {
			$item = trim( $item );
			if ( str_contains( $item, '..' ) ) {
				[$lo, $hi] = explode( '..', $item, 2 );
				if ( $val >= (int) $lo && $val <= (int) $hi ) {
					$matched = true;
					break;
				}
			} elseif ( $val === (int) $item ) {
				$matched = true;
				break;
			}
		}
		return $negate ? ! $matched : $matched;
	}

	// ---------------------------------------------------------------- locale & options helpers

	/**
	 * Resolve requested locales against the formatter kind's available ICU locales in order.
	 *
	 * @param array<string, mixed> $opts
	 * @return array{string, string, array<string, string>} [resolved base BCP47 locale, ICU locale, matched -u- keywords]
	 */
	private static function resolve_locale( string $kind, mixed $locales, array $opts = array() ): array {
		if ( array_key_exists( 'localeMatcher', $opts ) && JsUndefined::Value !== $opts['localeMatcher'] && ! in_array( $opts['localeMatcher'], array( 'lookup', 'best fit' ), true ) ) {
			throw new JsError( 'Invalid localeMatcher option', 'RangeError' );
		}
		$tags = self::canonicalize_locale_list( $locales );
		foreach ( $tags as $tag ) {
			[$base, $u_keywords] = self::split_locale_extensions( $tag );
			$matched             = self::best_available_locale( $kind, $base );
			if ( null !== $matched ) {
				$icu = str_replace( '-', '_', $matched );
				return array( $matched, $icu, $u_keywords );
			}
		}

		// Fall back to host default locale only when no requested locale matched.
		$default = \Locale::getDefault();
		if ( '' === $default ) {
			$default = 'en_US';
		}
		$bcp_raw = str_replace( '_', '-', explode( '@', $default, 2 )[0] );
		$matched = self::best_available_locale( $kind, $bcp_raw ) ?? 'en';
		return array( $matched, str_replace( '-', '_', $matched ), array() );
	}

	/**
	 * ECMA-402 `BestAvailableLocale(availableLocales, locale)`.
	 * Strips trailing subtags until a supported ICU locale for `$kind` matches, or returns null.
	 */
	private static function best_available_locale( string $kind, string $base_bcp ): ?string {
		$available = self::available_locales( $kind );
		$candidate = $base_bcp;
		while ( '' !== $candidate ) {
			$key = strtolower( $candidate );
			if ( isset( $available[ $key ] ) ) {
				return $available[ $key ];
			}
			$pos = strrpos( $candidate, '-' );
			if ( false === $pos ) {
				return null;
			}
			if ( $pos >= 2 && '-' === $candidate[ $pos - 2 ] ) {
				$pos -= 2;
			}
			$candidate = substr( $candidate, 0, $pos );
		}
		return null;
	}

	/**
	 * Cached map of lowercase BCP 47 tag => canonical BCP 47 tag for a formatter kind.
	 *
	 * @return array<string, string>
	 */
	private static function available_locales( string $kind ): array {
		static $cache = array();
		$bucket       = 'DateTimeFormat' === $kind || 'NumberFormat' === $kind ? 'root' : $kind;
		if ( isset( $cache[ $bucket ] ) ) {
			return $cache[ $bucket ];
		}
		$raw = array();
		if ( 'root' === $bucket ) {
			$list = \ResourceBundle::getLocales( '' );
			if ( is_array( $list ) ) {
				$raw = $list;
			}
		} elseif ( 'Collator' === $bucket ) {
			$list = \ResourceBundle::getLocales( 'ICUDATA-coll' );
			if ( is_array( $list ) ) {
				$raw = $list;
			}
		} elseif ( 'PluralRules' === $bucket ) {
			$rb = \ResourceBundle::create( 'plurals', 'ICUDATA', false );
			if ( null !== $rb ) {
				foreach ( array( 'locales', 'locales_ordinals' ) as $sub_key ) {
					$sub = $rb->get( $sub_key );
					if ( $sub instanceof \ResourceBundle ) {
						foreach ( $sub as $loc_key => $unused ) {
							if ( is_string( $loc_key ) && 'root' !== $loc_key ) {
								$raw[] = $loc_key;
							}
						}
					}
				}
			}
		}

		$map = array();
		foreach ( $raw as $loc ) {
			if ( '' === $loc || 'root' === $loc ) {
				continue;
			}
			$bcp                       = self::format_bcp47_casing( str_replace( '_', '-', $loc ) );
			$map[ strtolower( $bcp ) ] = $bcp;
		}
		$cache[ $bucket ] = $map;
		return $map;
	}

	/** @return list<string> */
	private static function canonicalize_locale_list( mixed $locales ): array {
		if ( JsUndefined::Value === $locales ) {
			return array();
		}
		if ( is_string( $locales ) ) {
			return array( self::validate_locale_tag( $locales ) );
		}
		if ( $locales instanceof JsArray ) {
			$out = array();
			foreach ( $locales->a as $item ) {
				if ( ! is_string( $item ) ) {
					throw new JsError( 'Language ID should be string', 'TypeError' );
				}
				$tag = self::validate_locale_tag( $item );
				if ( ! in_array( $tag, $out, true ) ) {
					$out[] = $tag;
				}
			}
			return $out;
		}
		if ( $locales instanceof JsObject ) {
			return array();
		}
		throw new JsError( 'Incorrect locale information provided', 'TypeError' );
	}

	/**
	 * Validate a BCP 47 / UTS #35 Unicode Locale Identifier and canonicalize aliases and casing.
	 * Rejects malformed structures such as duplicate regions (`en-US-GB`) or incomplete extensions (`en-u`).
	 */
	private static function validate_locale_tag( string $tag ): string {
		if ( '' === $tag || preg_match( '/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/D', $tag ) !== 1 ) {
			throw new JsError( "Invalid language tag: $tag", 'RangeError' );
		}
		$parts = explode( '-', $tag );
		$count = count( $parts );

		// 1. unicode_language_subtag = alpha{2,3} | alpha{5,8}
		$lang_raw = $parts[0];
		if ( preg_match( '/^(?:[A-Za-z]{2,3}|[A-Za-z]{5,8})$/D', $lang_raw ) !== 1 ) {
			throw new JsError( "Invalid language tag: $tag", 'RangeError' );
		}
		$lang     = strtolower( $lang_raw );
		$script   = null;
		$region   = null;
		$variants = array();
		$i        = 1;

		// 2. Optional unicode_script_subtag = alpha{4}
		if ( $i < $count && preg_match( '/^[A-Za-z]{4}$/D', $parts[ $i ] ) === 1 ) {
			$script = ucfirst( strtolower( $parts[ $i ] ) );
			++$i;
		}

		// 3. Optional unicode_region_subtag = alpha{2} | digit{3}
		if ( $i < $count && preg_match( '/^(?:[A-Za-z]{2}|[0-9]{3})$/D', $parts[ $i ] ) === 1 ) {
			$region = strtoupper( $parts[ $i ] );
			++$i;
		}

		// 4. Zero or more unicode_variant_subtag = alphanum{5,8} | digit alphanum{3}
		$seen_variants = array();
		while ( $i < $count && strlen( $parts[ $i ] ) > 1 ) {
			$v = $parts[ $i ];
			if ( preg_match( '/^(?:[A-Za-z0-9]{5,8}|[0-9][A-Za-z0-9]{3})$/D', $v ) !== 1 ) {
				throw new JsError( "Invalid language tag: $tag", 'RangeError' );
			}
			$v_low = strtolower( $v );
			if ( isset( $seen_variants[ $v_low ] ) ) {
				throw new JsError( "Invalid language tag: $tag", 'RangeError' );
			}
			$seen_variants[ $v_low ] = true;
			$variants[]              = $v_low;
			++$i;
		}

		// 5. Extensions (non-x singletons, then optional -x- private use).
		$extensions      = array();
		$private_subtags = null;
		$seen_singletons = array();
		while ( $i < $count ) {
			$singleton = strtolower( $parts[ $i ] );
			if ( 1 !== strlen( $singleton ) ) {
				throw new JsError( "Invalid language tag: $tag", 'RangeError' );
			}
			++$i;
			if ( 'x' === $singleton ) {
				$priv = array();
				while ( $i < $count ) {
					$sub = $parts[ $i ];
					if ( preg_match( '/^[A-Za-z0-9]{1,8}$/D', $sub ) !== 1 ) {
						throw new JsError( "Invalid language tag: $tag", 'RangeError' );
					}
					$priv[] = strtolower( $sub );
					++$i;
				}
				if ( array() === $priv ) {
					throw new JsError( "Invalid language tag: $tag", 'RangeError' );
				}
				$private_subtags = $priv;
				break;
			}
			if ( isset( $seen_singletons[ $singleton ] ) ) {
				throw new JsError( "Invalid language tag: $tag", 'RangeError' );
			}
			$seen_singletons[ $singleton ] = true;

			$ext_subs = array();
			while ( $i < $count && strlen( $parts[ $i ] ) > 1 ) {
				$sub = $parts[ $i ];
				if ( preg_match( '/^[A-Za-z0-9]{2,8}$/D', $sub ) !== 1 ) {
					throw new JsError( "Invalid language tag: $tag", 'RangeError' );
				}
				$ext_subs[] = strtolower( $sub );
				++$i;
			}
			if ( array() === $ext_subs ) {
				throw new JsError( "Invalid language tag: $tag", 'RangeError' );
			}
			if ( 'u' === $singleton ) {
				$ext_subs = self::canonicalize_u_extension( $ext_subs, $tag );
			}
			$extensions[ $singleton ] = $ext_subs;
		}

		// 6. Canonicalize language, script, territory, and variant aliases via CLDR metadata.
		[$lang, $script, $region, $variants] = self::canonicalize_aliases( $lang, $script, $region, $variants );

		$out = array( $lang );
		if ( null !== $script ) {
			$out[] = $script;
		}
		if ( null !== $region ) {
			$out[] = $region;
		}
		sort( $variants, SORT_STRING );
		foreach ( $variants as $v ) {
			$out[] = $v;
		}
		ksort( $extensions, SORT_STRING );
		foreach ( $extensions as $s => $subs ) {
			$out[] = $s;
			foreach ( $subs as $sub ) {
				$out[] = $sub;
			}
		}
		if ( null !== $private_subtags ) {
			$out[] = 'x';
			foreach ( $private_subtags as $sub ) {
				$out[] = $sub;
			}
		}
		return implode( '-', $out );
	}

	/**
	 * Validate and canonicalize `-u-` Unicode locale extension subtags (attributes + sorted key/type pairs).
	 *
	 * @param list<string> $subs
	 * @return list<string>
	 */
	private static function canonicalize_u_extension( array $subs, string $tag ): array {
		$attrs    = array();
		$keywords = array();
		$n        = count( $subs );
		$i        = 0;

		// Attributes: alphanum{3,8} before the first 2-char key.
		while ( $i < $n && strlen( $subs[ $i ] ) >= 3 ) {
			if ( preg_match( '/^[a-z0-9]{3,8}$/D', $subs[ $i ] ) !== 1 ) {
				throw new JsError( "Invalid language tag: $tag", 'RangeError' );
			}
			$attrs[ $subs[ $i ] ] = true;
			++$i;
		}

		// Keywords: key (alphanum alpha) followed by zero or more types (alphanum{3,8}).
		while ( $i < $n ) {
			$key = $subs[ $i ];
			if ( preg_match( '/^[a-z0-9][a-z]$/D', $key ) !== 1 ) {
				throw new JsError( "Invalid language tag: $tag", 'RangeError' );
			}
			++$i;
			$types = array();
			while ( $i < $n && strlen( $subs[ $i ] ) >= 3 ) {
				if ( preg_match( '/^[a-z0-9]{3,8}$/D', $subs[ $i ] ) !== 1 ) {
					throw new JsError( "Invalid language tag: $tag", 'RangeError' );
				}
				$types[] = $subs[ $i ];
				++$i;
			}
			if ( ! array_key_exists( $key, $keywords ) ) {
				$keywords[ $key ] = $types;
			}
		}

		if ( array() === $attrs && array() === $keywords ) {
			throw new JsError( "Invalid language tag: $tag", 'RangeError' );
		}

		$out       = array();
		$attr_list = array_keys( $attrs );
		sort( $attr_list, SORT_STRING );
		foreach ( $attr_list as $a ) {
			$out[] = $a;
		}
		ksort( $keywords, SORT_STRING );
		foreach ( $keywords as $k => $types ) {
			$out[] = $k;
			if ( array( 'true' ) === $types ) {
				continue;
			}
			foreach ( $types as $t ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/**
	 * Apply CLDR language, script, territory, and variant aliases from ICU `metadata` bundle.
	 *
	 * @param list<string> $variants
	 * @return array{string, ?string, ?string, list<string>}
	 */
	private static function canonicalize_aliases( string $lang, ?string $script, ?string $region, array $variants ): array {
		static $aliases = null;
		if ( null === $aliases ) {
			$aliases = array(
				'language'  => array(),
				'script'    => array(),
				'territory' => array(),
				'variant'   => array(),
			);
			$meta    = \ResourceBundle::create( 'metadata', 'ICUDATA', false );
			$root    = null !== $meta ? $meta->get( 'alias' ) : null;
			if ( $root instanceof \ResourceBundle ) {
				foreach ( array_keys( $aliases ) as $section ) {
					$sub = $root->get( $section );
					if ( ! $sub instanceof \ResourceBundle ) {
						continue;
					}
					foreach ( $sub as $k => $entry ) {
						if ( is_string( $k ) && $entry instanceof \ResourceBundle ) {
							$rep = $entry->get( 'replacement' );
							if ( is_string( $rep ) && '' !== $rep ) {
								$aliases[ $section ][ $k ] = $rep;
							}
						}
					}
				}
			}
		}

		// Try combined lang_region or lang alias replacement (e.g. iw -> he, sh -> sr_Latn, cnr -> sr_ME).
		$lang_rep = null;
		if ( null !== $region && isset( $aliases['language'][ $lang . '_' . $region ] ) ) {
			$lang_rep = $aliases['language'][ $lang . '_' . $region ];
			$region   = null;
		} elseif ( isset( $aliases['language'][ $lang ] ) ) {
			$lang_rep = $aliases['language'][ $lang ];
		}
		if ( null !== $lang_rep ) {
			$rep_parts = explode( '_', $lang_rep );
			$lang      = strtolower( $rep_parts[0] );
			$rep_count = count( $rep_parts );
			for ( $r = 1; $r < $rep_count; $r++ ) {
				$seg = $rep_parts[ $r ];
				if ( null === $script && preg_match( '/^[A-Za-z]{4}$/D', $seg ) === 1 ) {
					$script = ucfirst( strtolower( $seg ) );
				} elseif ( null === $region && preg_match( '/^(?:[A-Za-z]{2}|[0-9]{3})$/D', $seg ) === 1 ) {
					$region = strtoupper( $seg );
				}
			}
		}

		if ( null !== $script && isset( $aliases['script'][ $script ] ) ) {
			$script = ucfirst( strtolower( $aliases['script'][ $script ] ) );
		}
		if ( null !== $region && isset( $aliases['territory'][ $region ] ) ) {
			$first  = explode( ' ', $aliases['territory'][ $region ] )[0];
			$region = strtoupper( $first );
		}
		foreach ( $variants as $idx => $v ) {
			$upper = strtoupper( $v );
			if ( isset( $aliases['variant'][ $upper ] ) ) {
				$variants[ $idx ] = strtolower( $aliases['variant'][ $upper ] );
			} elseif ( isset( $aliases['variant'][ $v ] ) ) {
				$variants[ $idx ] = strtolower( $aliases['variant'][ $v ] );
			}
		}

		return array( $lang, $script, $region, array_values( array_unique( $variants ) ) );
	}

	/**
	 * Split a canonical BCP 47 tag into its base language-id and parsed `-u-` extension keywords.
	 *
	 * @return array{string, array<string, string>}
	 */
	private static function split_locale_extensions( string $tag ): array {
		$parts = explode( '-', $tag );
		$base  = array( $parts[0] );
		$n     = count( $parts );
		$i     = 1;
		while ( $i < $n && strlen( $parts[ $i ] ) > 1 ) {
			$base[] = $parts[ $i ];
			++$i;
		}
		$u_keywords = array();
		while ( $i < $n ) {
			$s = $parts[ $i ];
			++$i;
			if ( 'x' === $s ) {
				break;
			}
			$subs = array();
			while ( $i < $n && strlen( $parts[ $i ] ) > 1 ) {
				$subs[] = $parts[ $i ];
				++$i;
			}
			if ( 'u' === $s ) {
				$j = 0;
				$m = count( $subs );
				while ( $j < $m && strlen( $subs[ $j ] ) >= 3 ) {
					++$j;
				}
				while ( $j < $m ) {
					$k = $subs[ $j ];
					++$j;
					$types = array();
					while ( $j < $m && strlen( $subs[ $j ] ) >= 3 ) {
						$types[] = $subs[ $j ];
						++$j;
					}
					$u_keywords[ $k ] = array() === $types ? 'true' : implode( '-', $types );
				}
			}
		}
		return array( implode( '-', $base ), $u_keywords );
	}

	/** @param array<string, string> $u_keywords */
	private static function attach_unicode_keywords( string $base_locale, array $u_keywords ): string {
		if ( array() === $u_keywords ) {
			return $base_locale;
		}
		ksort( $u_keywords, SORT_STRING );
		$out = $base_locale . '-u';
		foreach ( $u_keywords as $k => $v ) {
			$out .= '-' . $k;
			if ( 'true' !== $v && '' !== $v ) {
				$out .= '-' . $v;
			}
		}
		return $out;
	}

	private static function format_bcp47_casing( string $tag ): string {
		$parts    = explode( '-', $tag );
		$parts[0] = strtolower( $parts[0] );
		$count    = count( $parts );
		for ( $i = 1; $i < $count; $i++ ) {
			$sub = $parts[ $i ];
			$len = strlen( $sub );
			if ( 4 === $len && ctype_alpha( $sub ) ) {
				$parts[ $i ] = ucfirst( strtolower( $sub ) );
			} elseif ( 2 === $len && ctype_alpha( $sub ) ) {
				$parts[ $i ] = strtoupper( $sub );
			} else {
				$parts[ $i ] = strtolower( $sub );
			}
		}
		return implode( '-', $parts );
	}

	private static function default_numbering_system( string $icu_locale ): string {
		$base = explode( '@', $icu_locale, 2 )[0];
		$rb   = \ResourceBundle::create( $base, 'ICUDATA', true );
		if ( null !== $rb ) {
			$ne = $rb->get( 'NumberElements' );
			if ( $ne instanceof \ResourceBundle ) {
				$def = $ne->get( 'default' );
				if ( is_string( $def ) && '' !== $def ) {
					return $def;
				}
			}
		}
		return 'latn';
	}

	/** Set or replace an ICU locale keyword (`@key=value`). */
	private static function with_unicode_ext( string $icu_locale, string $key, string $value ): string {
		$parts = explode( '@', $icu_locale, 2 );
		$base  = $parts[0];
		$kws   = array();
		if ( isset( $parts[1] ) && '' !== $parts[1] ) {
			foreach ( explode( ';', $parts[1] ) as $pair ) {
				if ( str_contains( $pair, '=' ) ) {
					[$k, $v]   = explode( '=', $pair, 2 );
					$kws[ $k ] = $v;
				}
			}
		}
		$kws[ $key ] = $value;
		$encoded     = array();
		foreach ( $kws as $k => $v ) {
			$encoded[] = $k . '=' . $v;
		}
		return $base . '@' . implode( ';', $encoded );
	}

	/** @return array<string, mixed> */
	private static function read_options( mixed $options ): array {
		if ( JsUndefined::Value === $options ) {
			return array();
		}
		if ( null === $options ) {
			throw new JsError( 'Cannot convert undefined or null to object', 'TypeError' );
		}
		if ( $options instanceof JsObject ) {
			return $options->p;
		}
		if ( is_array( $options ) ) {
			return $options;
		}
		return array();
	}

	private static function digit_opt( mixed $value, int $min, int $max, string $name ): int {
		$n = (float) Js::toNumber( $value );
		if ( is_nan( $n ) || $n < $min || $n > $max ) {
			throw new JsError( "$name value is out of range", 'RangeError' );
		}
		return (int) floor( $n );
	}
}
