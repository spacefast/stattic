<?php

declare(strict_types=1);

namespace SpacePress;

/** A JavaScript `Error` (or subclass, named by $jsName) thrown by compiled code or a Js helper. */
class JsError extends \Exception {

	/** `AggregateError.errors`: the rejection reasons, in iterable order. */
	public ?JsArray $errors = null;

	/** The JavaScript error code attached by a Node built-in. */
	public ?string $node_code = null;

	/** Optional RFC 9457 error code when an uncaught host error maps to an HTTP problem. */
	public ?string $errorCode = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Match HttpError::$errorCode.

	/** Optional HTTP status when an uncaught host error maps to an HTTP problem. */
	public ?int $httpStatus = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Match JsError camelCase properties.

	public static function node( string $message, string $name, string $code ): self {
		$error            = new self( $message, $name );
		$error->node_code = $code;
		return $error;
	}

	/** Host error that behaves as a catchable JS error and preserves its HTTP problem code if uncaught. */
	public static function host( int $status, string $code, string $message, string $name = 'TypeError' ): self {
		$error             = new self( $message, $name );
		$error->errorCode  = $code; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Match HttpError::$errorCode.
		$error->httpStatus = $status; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Match JsError camelCase properties.
		return $error;
	}

	public function __construct( string $message, public readonly string $jsName = 'Error', public bool $hasMessage = true ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		parent::__construct( $message );
	}

	/** `delete error.message`: reads fall back to Error.prototype.message, the empty string. */
	public function deleteMessage(): void {
		$this->message    = '';
		$this->hasMessage = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
	}

	/** Receipt snapshots persist JS-visible fields, never PHP frames containing callbacks. */
	public function __serialize(): array {
		return array( $this->getMessage(), $this->jsName, $this->hasMessage, $this->node_code, $this->errorCode, $this->httpStatus ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Preserve the existing PHP property name.
	}

	public function __unserialize( array $data ): void {
		$this->__construct( $data[0], $data[1], $data[2] );
		$this->node_code  = $data[3] ?? null;
		$this->errorCode  = $data[4] ?? null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Match HttpError::$errorCode.
		$this->httpStatus = $data[5] ?? null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Match JsError camelCase properties.
	}
}
