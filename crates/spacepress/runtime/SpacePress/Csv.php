<?php

declare(strict_types=1);

namespace SpacePress;

final class Csv {

	private const MAX_BYTES   = 262144;
	private const MAX_RECORDS = 4096;
	private const MAX_CELLS   = 65536;

	public static function parse( mixed $text, mixed $delimiter ): JsArray {
		if ( ! is_string( $text ) || strlen( $text ) > self::MAX_BYTES ) {
			throw HttpError::invalidInput( 'CSV input must be text of at most 262144 bytes.' );
		}
		if ( ! is_string( $delimiter ) || strlen( $delimiter ) !== 1 || str_contains( "\"\r\n\0", $delimiter ) ) {
			throw HttpError::invalidInput( 'CSV requires a single-byte delimiter other than a quote, line ending or NUL.' );
		}
		$stream = fopen( 'php://memory', 'w+b' );
		if ( false === $stream ) {
			throw new \RuntimeException( 'Could not open the CSV stream.' );
		}
		try {
			if ( fwrite( $stream, $text ) !== strlen( $text ) || fseek( $stream, str_starts_with( $text, "\xef\xbb\xbf" ) ? 3 : 0 ) !== 0 ) {
				throw new \RuntimeException( 'Could not prepare the CSV stream.' );
			}
			$records = array();
			$cells   = 0;
			while ( true ) {
				$record = fgetcsv( $stream, null, $delimiter, '"', '' );
				if ( false === $record ) {
					break;
				}
				$cells += count( $record );
				if ( count( $records ) >= self::MAX_RECORDS || $cells > self::MAX_CELLS ) {
					throw HttpError::invalidInput( 'CSV exceeds 4096 records or 65536 cells.' );
				}
				// PHP represents a blank line as [null]. The public result is string[][].
				$records[] = new JsArray( array( null ) === $record ? array( '' ) : $record );
			}
			if ( ! feof( $stream ) ) {
				throw new \RuntimeException( 'Could not read the CSV stream.' );
			}
			return new JsArray( $records );
		} finally {
			fclose( $stream );
		}
	}
}
