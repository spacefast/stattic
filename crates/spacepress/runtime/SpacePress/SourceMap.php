<?php

declare(strict_types=1);

namespace SpacePress;

/**
 * Rewrites PHP stack frames from compiled `sp/app/functions.php` into original
 * TypeScript locations (`sp/.../*.ts:line`) using the sibling `functions.map.php`.
 *
 * Unmapped PHP runtime frames are omitted so internal host paths never leak into
 * JavaScript `error.stack` values.
 */
final class SourceMap {

	/** @var array<string, ?array{files: list<string>, keys: list<int>, lines: array<int, ?array{0: int, 1: int}>}> */
	private static array $cache = array();

	/** Format a `JsError` exception's `.stack` property with mapped TS frames. */
	public static function format_error_stack( JsError $error ): string {
		$header = Js::str( $error );
		$trace  = $error->getTrace();
		$frames = array();

		// The throw/construction site ($file:$line) executes inside $trace[0]['function'].
		$frames[] = array(
			'file'     => $error->getFile(),
			'line'     => $error->getLine(),
			'function' => self::enclosing_function( $trace, 0 ),
		);
		$count    = count( $trace );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( isset( $trace[ $i ]['file'], $trace[ $i ]['line'] ) ) {
				$frames[] = array(
					'file'     => (string) $trace[ $i ]['file'],
					'line'     => (int) $trace[ $i ]['line'],
					'function' => self::enclosing_function( $trace, $i + 1 ),
				);
			}
		}

		return self::format_frames( $header, $frames );
	}

	/**
	 * Format a captured `debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)` stack for
	 * `class MyError extends Error` instances and `Error.captureStackTrace(target)`.
	 *
	 * @param list<array<string, mixed>> $trace
	 */
	public static function format_trace_stack( string $header, array $trace ): string {
		$frames = array();
		$count  = count( $trace );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( isset( $trace[ $i ]['file'], $trace[ $i ]['line'] ) ) {
				$frames[] = array(
					'file'     => (string) $trace[ $i ]['file'],
					'line'     => (int) $trace[ $i ]['line'],
					'function' => self::enclosing_function( $trace, $i + 1 ),
				);
			}
		}

		return self::format_frames( $header, $frames );
	}

	/**
	 * Resolve a compiled PHP `(file, line)` to `[ts_file, ts_line]`, or null if unmapped.
	 *
	 * @return ?array{0: string, 1: int}
	 */
	public static function lookup( string $php_file, int $php_line ): ?array {
		$map = self::load( $php_file );
		if ( null === $map || array() === $map['keys'] ) {
			return null;
		}
		// Binary search for the largest mapped PHP line <= $php_line.
		$keys = $map['keys'];
		$lo   = 0;
		$hi   = count( $keys ) - 1;
		$best = -1;
		while ( $lo <= $hi ) {
			$mid = ( $lo + $hi ) >> 1;
			if ( $keys[ $mid ] <= $php_line ) {
				$best = $mid;
				$lo   = $mid + 1;
			} else {
				$hi = $mid - 1;
			}
		}
		if ( $best < 0 ) {
			return null;
		}
		$entry = $map['lines'][ $keys[ $best ] ] ?? null;
		if ( null === $entry ) {
			return null;
		}
		$ts_file = $map['files'][ $entry[0] ] ?? null;
		return null === $ts_file ? null : array( $ts_file, $entry[1] );
	}

	/**
	 * @param list<array{file: string, line: int, function: string}> $frames
	 */
	private static function format_frames( string $header, array $frames ): string {
		$out  = array();
		$prev = null;
		foreach ( $frames as $frame ) {
			$mapped = self::lookup( $frame['file'], $frame['line'] );
			if ( null === $mapped ) {
				continue;
			}
			[$ts_file, $ts_line] = $mapped;
			$fn                  = self::clean_function_name( $frame['function'] );
			$line                = '' === $fn
				? "    at {$ts_file}:{$ts_line}"
				: "    at {$fn} ({$ts_file}:{$ts_line})";
			if ( $line === $prev ) {
				continue;
			}
			$out[] = $line;
			$prev  = $line;
		}
		if ( array() === $out ) {
			return $header;
		}
		return $header . "\n" . implode( "\n", $out );
	}

	/**
	 * @param list<array<string, mixed>> $trace
	 */
	private static function enclosing_function( array $trace, int $index ): string {
		if ( ! isset( $trace[ $index ] ) ) {
			return '';
		}
		$frame = $trace[ $index ];
		if ( isset( $frame['class'] ) ) {
			return '';
		}
		return isset( $frame['function'] ) ? (string) $frame['function'] : '';
	}

	private static function clean_function_name( string $name ): string {
		if ( '' === $name || str_contains( $name, '{closure' ) || in_array( $name, array( 'include', 'include_once', 'require', 'require_once' ), true ) ) {
			return '';
		}
		if ( str_starts_with( $name, 'SpacePressApp\\' ) ) {
			$name = substr( $name, strlen( 'SpacePressApp\\' ) );
		}
		// Strip trailing `__body` / `__root` compiler wrapper suffixes when present.
		if ( str_ends_with( $name, '__body' ) ) {
			$name = substr( $name, 0, -6 );
		}
		return $name;
	}

	/**
	 * @return ?array{files: list<string>, keys: list<int>, lines: array<int, ?array{0: int, 1: int}>}
	 */
	private static function load( string $php_file ): ?array {
		if ( array_key_exists( $php_file, self::$cache ) ) {
			return self::$cache[ $php_file ];
		}
		if ( '' === $php_file || ! str_ends_with( $php_file, '.php' ) ) {
			return self::$cache[ $php_file ] = null; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found -- Cache lookup result.
		}
		$map_file = substr( $php_file, 0, -4 ) . '.map.php';
		if ( ! is_file( $map_file ) ) {
			return self::$cache[ $php_file ] = null; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found -- Cache lookup result.
		}
		$data = require $map_file;
		if ( ! is_array( $data ) || ! isset( $data['files'], $data['lines'] ) || ! is_array( $data['files'] ) || ! is_array( $data['lines'] ) ) {
			return self::$cache[ $php_file ] = null; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found -- Cache lookup result.
		}
		$keys = array_map( 'intval', array_keys( $data['lines'] ) );
		sort( $keys );
		return self::$cache[ $php_file ] = array( // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found -- Cache lookup result.
			'files' => $data['files'],
			'keys'  => $keys,
			'lines' => $data['lines'],
		);
	}
}
