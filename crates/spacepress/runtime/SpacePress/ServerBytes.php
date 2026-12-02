<?php

declare(strict_types=1);

namespace SpacePress;

use SpacePress\Node\Buffer;
use SpacePress\Node\Zlib;

/** Byte-oriented helpers exported by spacepress/server. */
final class ServerBytes {
	public static function exports(): array {
		$exports = array( 'xxHash32' => self::xxhash32( ... ) );
		foreach ( array(
			'deflateSync' => 'deflateRaw',
			'inflateSync' => 'inflateRaw',
			'gzipSync'    => 'gzip',
			'gunzipSync'  => 'gunzip',
		) as $method => $mode ) {
			$exports[ $method ] = static function ( mixed $input = JsUndefined::Value, mixed ...$options ) use ( $mode, $method ): JsTypedArray {
				if ( array() !== $options ) {
					throw new JsError( "bytes.$method takes one input and uses default compression settings", 'TypeError' );
				}
				return Zlib::single_stream( $mode, Buffer::bytes( $input, 'input' ) );
			};
		}
		return $exports;
	}

	private static function xxhash32( mixed $input = JsUndefined::Value, mixed $seed = JsUndefined::Value ): int|float {
		$bytes = Buffer::bytes( $input, 'input' );
		if ( JsUndefined::Value === $seed ) {
			$seed = 0;
		}
		if ( ( ! is_int( $seed ) && ! is_float( $seed ) ) || ! is_finite( (float) $seed ) || $seed < 0 || $seed > 4294967295 || floor( $seed ) !== (float) $seed ) {
			throw new JsError( 'xxHash32 seed must be an unsigned 32-bit integer', 'RangeError' );
		}
		// PHP's seed is a signed platform integer. Its low 32 bits are the xxHash32 seed.
		$signed = (int) ( $seed >= 2147483648 ? $seed - 4294967296 : $seed );
		return hexdec( hash( 'xxh32', $bytes, false, array( 'seed' => $signed ) ) );
	}
}
