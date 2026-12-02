<?php

declare(strict_types=1);

namespace SpacePress;

/**
 * What `await fetch(...)` returns: the WHATWG Response fields a handler reads. The body was read
 * in full before the call returned; `text()` and `json()` may consume it once, as in fetch.
 */
final class FetchResponse implements \JsonSerializable, \Stringable {

	public readonly bool $ok;
	private bool $used = false;

	public function __construct(
		public readonly int $status,
		public readonly string $statusText, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		public readonly string $url,
		public readonly bool $redirected,
		public readonly FetchHeaders $headers,
		private readonly string $body,
	) {
		$this->ok = $status >= 200 && $status <= 299;
	}

	public function bodyUsed(): bool {
		return $this->used;
	}

	public function text(): string {
		if ( $this->used ) {
			throw new JsError( 'Body is unusable: Body has already been read', 'TypeError' );
		}
		$this->used = true;

		return $this->body;
	}

	public function json(): mixed {
		return Js::jsonParse( $this->text() );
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
		return array(
			'status'  => $this->status,
			'headers' => $this->headers->sorted(),
			'body'    => $this->body,
		);
	}
}
