<?php

declare(strict_types=1);

namespace SpacePress;

/**
 * What `await fetch(...)` returns: the WHATWG Response fields and streaming body (`ReadableStream`).
 * `text()`, `json()`, `arrayBuffer()`, `bytes()` and `blob()` return promises that consume the body once.
 */
final class FetchResponse implements \JsonSerializable, \Stringable {

	public readonly bool $ok;
	private readonly bool $decoded_transport;
	private bool $used = false;
	private ?string $raw_body;
	private ?JsReadableStream $stream;

	public function __construct(
		public readonly int $status,
		public readonly string $statusText, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		public readonly string $url,
		public readonly bool $redirected,
		public readonly FetchHeaders $headers,
		string|JsReadableStream|null $body = null,
		?bool $decoded_transport = null,
	) {
		$this->ok                = $status >= 200 && $status <= 299;
		$this->raw_body          = is_string( $body ) ? $body : null;
		$this->stream            = $body instanceof JsReadableStream ? $body : null;
		$this->decoded_transport = $decoded_transport ?? ( '' !== $url );
	}

	public function body(): ?JsReadableStream {
		if ( null !== $this->stream ) {
			return $this->stream;
		}
		if ( null === $this->raw_body ) {
			return null;
		}
		if ( $this->used ) {
			$this->stream            = new JsReadableStream(
				new JsObject(
					array(
						'start' => static function ( mixed $controller ): JsUndefined {
							Js::dynamicCallMethod( $controller, 'close', new JsArray() );
							return JsUndefined::Value;
						},
					)
				),
				new JsObject( array( 'highWaterMark' => 0 ) )
			);
			$this->stream->disturbed = true;
			return $this->stream;
		}
		$bytes        = $this->raw_body;
		$sent         = false;
		$this->stream = new JsReadableStream(
			new JsObject(
				array(
					'pull' => static function ( mixed $controller ) use ( $bytes, &$sent ): JsUndefined {
						if ( ! $sent ) {
							$sent = true;
							if ( '' !== $bytes ) {
								Js::dynamicCallMethod( $controller, 'enqueue', new JsArray( array( JsTypedArray::fromBytes( $bytes ) ) ) );
							}
						}
						Js::dynamicCallMethod( $controller, 'close', new JsArray() );
						return JsUndefined::Value;
					},
				)
			),
			new JsObject( array( 'highWaterMark' => 0 ) )
		);
		return $this->stream;
	}

	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Match WHATWG Response.bodyUsed.
	public function bodyUsed(): bool {
		return $this->used || ( null !== $this->stream && $this->stream->disturbed );
	}

	private function read_bytes(): JsPromise {
		if ( null === $this->stream && null === $this->raw_body ) {
			return JsPromise::from( '' );
		}
		if ( $this->bodyUsed() || ( null !== $this->stream && $this->stream->locked() ) ) {
			return JsPromise::rejected( new JsError( 'Body is unusable: Body has already been read', 'TypeError' ) );
		}
		$this->used = true;
		if ( null === $this->stream ) {
			return JsPromise::from( $this->raw_body );
		}
		$stream = $this->stream;
		return JsJobs::async(
			static function () use ( $stream ): string {
				$reader = $stream->getReader();
				$out    = '';
				try {
					while ( true ) {
						$result = JsJobs::await( Js::dynamicCallMethod( $reader, 'read', new JsArray() ) );
						if ( Js::truthy( Js::dynamicGet( $result, 'done' ) ) ) {
							break;
						}
						$chunk = Js::dynamicGet( $result, 'value' );
						$out  .= match ( true ) {
							is_string( $chunk ) => $chunk,
							$chunk instanceof JsArrayBuffer => $chunk->bytes,
							$chunk instanceof JsTypedArray, $chunk instanceof JsDataView => $chunk->bytes(),
							default => Js::str( $chunk ),
						};
					}
				} finally {
					Js::dynamicCallMethod( $reader, 'releaseLock', new JsArray() );
				}
				return $out;
			}
		);
	}

	public function text(): JsPromise {
		return $this->read_bytes()->then( static fn ( string $bytes ): string => JsText::decode( $bytes ) );
	}

	public function json(): JsPromise {
		return $this->text()->then( static fn ( string $text ): mixed => Js::jsonParse( $text ) );
	}

	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Match WHATWG Response.arrayBuffer.
	public function arrayBuffer(): JsPromise {
		return $this->read_bytes()->then( static fn ( string $bytes ): JsArrayBuffer => new JsArrayBuffer( $bytes ) );
	}

	public function bytes(): JsPromise {
		return $this->read_bytes()->then( static fn ( string $bytes ): JsTypedArray => JsTypedArray::fromBytes( $bytes ) );
	}

	public function blob(): JsPromise {
		$type = strtolower( $this->headers->get( 'content-type' ) ?? '' );
		return $this->read_bytes()->then(
			static fn ( string $bytes ): JsBlob => new JsBlob( $bytes, $type, null, 0, '' === $bytes ? array() : array( strlen( $bytes ) ) )
		);
	}

	public function jsonSerialize(): \stdClass {
		return new \stdClass();
	}

	public function __toString(): string {
		return '[object Response]';
	}

	/** Build a JSON response from a route handler. */
	public static function from_json( mixed $data, mixed $init = null ): self {
		$body     = Js::jsonStringify( JsBinary::refuseWire( $data, 'Response.json' ) ) ?? 'null';
		$response = self::from( $body, $init );
		if ( ! $response->headers->has( 'content-type' ) ) {
			$response->headers->set( 'content-type', 'application/json; charset=utf-8' );
		}
		return $response;
	}

	/** Construct a Response from authored route code. */
	public static function from( string $body = '', mixed $init = null ): self {
		$options     = is_array( $init ) ? $init : ( $init instanceof JsObject ? $init->p : array() );
		$status      = $options['status'] ?? 200;
		$status_text = $options['statusText'] ?? '';
		$raw_headers = $options['headers'] ?? null;
		$headers     = $raw_headers instanceof FetchHeaders
			? new FetchHeaders( $raw_headers->sorted() )
			: new FetchHeaders( JsUndefined::Value === $raw_headers ? null : $raw_headers );

		return new self(
			JsUndefined::Value === $status ? 200 : (int) $status,
			JsUndefined::Value === $status_text ? '' : (string) $status_text,
			'',
			false,
			$headers,
			$body
		);
	}

	/** Route transport representation. */
	public function to_route_array(): array {
		$body = null !== $this->raw_body && null === $this->stream
			? $this->raw_body
			: (string) JsJobs::await( $this->read_bytes() );

		$headers = $this->headers->sorted();
		if ( $this->decoded_transport ) {
			// cURL decodes compressed responses (CURLOPT_ENCODING => ''), so wire content-encoding
			// and content-length headers no longer describe the decoded body forwarded to clients.
			unset( $headers['content-encoding'], $headers['content-length'] );
		}

		return array(
			'status'  => $this->status,
			'headers' => $headers,
			'body'    => $body,
		);
	}
}
