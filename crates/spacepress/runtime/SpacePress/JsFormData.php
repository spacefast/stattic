<?php

declare(strict_types=1);

namespace SpacePress;

/**
 * WHATWG `FormData` for outbound multipart/form-data fetch() requests.
 */
final class JsFormData implements \JsonSerializable, \Stringable {

	/** @var list<array{name: string, value: string|JsBlob}> */
	private array $entries = array();

	public function append( mixed $name, mixed $value, mixed $filename = JsUndefined::Value ): JsUndefined {
		$this->entries[] = array(
			'name'  => Js::str( $name ),
			'value' => self::entry_value( $value, $filename, 'append' ),
		);
		return JsUndefined::Value;
	}

	public function set( mixed $name, mixed $value, mixed $filename = JsUndefined::Value ): JsUndefined {
		$name  = Js::str( $name );
		$entry = array(
			'name'  => $name,
			'value' => self::entry_value( $value, $filename, 'set' ),
		);
		$out   = array();
		$added = false;
		foreach ( $this->entries as $existing ) {
			if ( $existing['name'] !== $name ) {
				$out[] = $existing;
			} elseif ( ! $added ) {
				$out[] = $entry;
				$added = true;
			}
		}
		if ( ! $added ) {
			$out[] = $entry;
		}
		$this->entries = $out;
		return JsUndefined::Value;
	}

	public function delete( mixed $name ): JsUndefined {
		$name          = Js::str( $name );
		$this->entries = array_values(
			array_filter( $this->entries, static fn ( array $e ): bool => $e['name'] !== $name )
		);
		return JsUndefined::Value;
	}

	public function get( mixed $name ): string|JsBlob|null {
		$name = Js::str( $name );
		foreach ( $this->entries as $entry ) {
			if ( $entry['name'] === $name ) {
				return $entry['value'];
			}
		}
		return null;
	}

	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Match WHATWG FormData.getAll.
	public function getAll( mixed $name ): JsArray {
		$name = Js::str( $name );
		$out  = array();
		foreach ( $this->entries as $entry ) {
			if ( $entry['name'] === $name ) {
				$out[] = $entry['value'];
			}
		}
		return new JsArray( $out );
	}

	public function has( mixed $name ): bool {
		$name = Js::str( $name );
		foreach ( $this->entries as $entry ) {
			if ( $entry['name'] === $name ) {
				return true;
			}
		}
		return false;
	}

	/** @return \Generator<int, array{name: string, value: string|JsBlob}> */
	private function pairs(): \Generator {
		for ( $i = 0; $i < count( $this->entries ); $i++ ) {
			yield $this->entries[ $i ];
		}
	}

	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Match WHATWG FormData.forEach.
	public function forEach( \Closure $callback ): JsUndefined {
		foreach ( $this->pairs() as $entry ) {
			$callback( $entry['value'], $entry['name'], $this );
		}
		return JsUndefined::Value;
	}

	/** @return \Generator<int, JsArray> */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Match JsUrlSearchParams iterator naming.
	public function entriesIterator(): \Generator {
		foreach ( $this->pairs() as $entry ) {
			yield new JsArray( array( $entry['name'], $entry['value'] ) );
		}
	}

	/** @return \Generator<int, string> */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Match JsUrlSearchParams iterator naming.
	public function keysIterator(): \Generator {
		foreach ( $this->pairs() as $entry ) {
			yield $entry['name'];
		}
	}

	/** @return \Generator<int, string|JsBlob> */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Match JsUrlSearchParams iterator naming.
	public function valuesIterator(): \Generator {
		foreach ( $this->pairs() as $entry ) {
			yield $entry['value'];
		}
	}

	/**
	 * Encode as RFC 7578 multipart/form-data, enforcing an optional maximum encoded byte limit
	 * before copying each part's bytes into the output buffer.
	 *
	 * @return array{0: string, 1: string} [boundary, body]
	 */
	public function encode( ?int $max_bytes = null ): array {
		$boundary    = '----SpacePressFormBoundary' . bin2hex( random_bytes( 16 ) );
		$closing     = "--{$boundary}--\r\n";
		$closing_len = strlen( $closing );
		if ( null !== $max_bytes && $closing_len > $max_bytes ) {
			throw JsError::host( 502, 'sp_fetch_payload_too_large', 'The fetch request body is too large.', 'TypeError' );
		}
		$out    = '';
		$length = 0;
		foreach ( $this->entries as $entry ) {
			$name = self::escape_param( $entry['name'] );
			$val  = $entry['value'];
			if ( $val instanceof JsBlob ) {
				$filename = self::escape_param( $val->name ?? 'blob' );
				$type     = '' !== $val->type ? $val->type : 'application/octet-stream';
				$header   = "--{$boundary}\r\n"
					. "Content-Disposition: form-data; name=\"{$name}\"; filename=\"{$filename}\"\r\n"
					. "Content-Type: {$type}\r\n\r\n";
				$payload  = $val->bytes;
			} else {
				$header  = "--{$boundary}\r\n"
					. "Content-Disposition: form-data; name=\"{$name}\"\r\n\r\n";
				$payload = $val;
			}
			$part_len = strlen( $header ) + strlen( $payload ) + 2;
			if ( null !== $max_bytes && $length + $part_len + $closing_len > $max_bytes ) {
				throw JsError::host( 502, 'sp_fetch_payload_too_large', 'The fetch request body is too large.', 'TypeError' );
			}
			$out    .= $header . $payload . "\r\n";
			$length += $part_len;
		}
		$out .= $closing;
		return array( $boundary, $out );
	}

	public function jsonSerialize(): \stdClass {
		return new \stdClass();
	}

	public function __toString(): string {
		return '[object FormData]';
	}

	private static function entry_value( mixed $value, mixed $filename, string $method ): string|JsBlob {
		if ( $value instanceof JsBlob ) {
			$resolved_name = JsUndefined::Value !== $filename ? Js::str( $filename ) : ( $value->name ?? 'blob' );
			if ( $resolved_name === $value->name ) {
				return $value;
			}
			return new JsBlob( $value->bytes, $value->type, $resolved_name, $value->lastModified ?: Js::now(), $value->parts ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Keep existing JsBlob property name.
		}
		if ( JsUndefined::Value !== $filename ) {
			throw new JsError( "Failed to execute '{$method}' on 'FormData': parameter 2 is not of type 'Blob'.", 'TypeError' );
		}
		return Js::str( $value );
	}

	private static function escape_param( string $value ): string {
		return strtr(
			$value,
			array(
				"\r" => '%0D',
				"\n" => '%0A',
				'"'  => '%22',
			)
		);
	}
}
