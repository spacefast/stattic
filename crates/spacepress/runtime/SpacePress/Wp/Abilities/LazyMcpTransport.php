<?php

declare(strict_types=1);

namespace SpacePress\Wp\Abilities;

use WP\MCP\Core\McpServer;
use WP\MCP\Domain\Utils\McpNameSanitizer;
use WP\MCP\Transport\HttpTransport;
use WP\MCP\Transport\Infrastructure\McpTransportContext;

/**
 * Version-resilient HTTP transport for the SpacePress app MCP server.
 *
 * Defers ability-to-tool registration (and therefore MCP schema projection across
 * supported protocol revisions) until an HTTP request actually asks for `tools/list`
 * or `tools/call`. Ordinary REST requests, route discovery, `initialize`, `ping`,
 * and non-tool methods incur zero tool registration or schema projection overhead.
 *
 * Works against any unpatched `mcp-adapter` release (`0.7.1`, `0.7.2+`, ...): if a
 * future major version changes `McpServer` internals without exposing a public
 * `register_tools()` method, {@see self::canDefer()} returns false and
 * {@see Register::mcp()} transparently falls back to eager registration.
 */
final class LazyMcpTransport extends HttpTransport {

	/** @var array<string, list<string>> ability names queued per server ID */
	private static array $pending = array();

	/** @var ?\ReflectionProperty cached reflection handle for McpServer::$component_registry */
	private static ?\ReflectionProperty $registry_property = null;
	private static bool $probed_registry                   = false;

	/**
	 * Whether deferred tool registration can safely hydrate tools onto an McpServer.
	 *
	 * Under WP-CLI's `mcp-adapter` commands (`wp mcp-adapter list|serve`), returns false
	 * so CLI inspection and STDIO transport always see the full tool list immediately.
	 */
	public static function canDefer(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches SpacePress PHP runtime camelCase convention.
		if ( ! class_exists( HttpTransport::class ) || ! class_exists( McpServer::class ) ) {
			return false;
		}
		if ( self::isMcpCliCommand() ) {
			return false;
		}
		if ( self::hasPublicRegisterTools( McpServer::class ) ) {
			return true;
		}

		return self::registryProperty() !== null;
	}

	/**
	 * Record ability names to register lazily on the given MCP server.
	 *
	 * @param string       $server_id Server ID passed to McpAdapter::create_server().
	 * @param list<string> $tools     Agent-visible ability names.
	 */
	public static function queue( string $server_id, array $tools ): void {
		self::$pending[ $server_id ] = array_values( $tools );
	}

	/**
	 * Pending ability names not yet registered on the given server.
	 *
	 * @param string $server_id Server ID.
	 * @return list<string>
	 */
	public static function pending( string $server_id ): array {
		return self::$pending[ $server_id ] ?? array();
	}

	/**
	 * Clear queued registrations (for test isolation).
	 */
	public static function reset(): void {
		self::$pending = array();
	}

	/**
	 * Initialize transport and register its REST route identically to HttpTransport.
	 */
	public function __construct( McpTransportContext $transport_context ) {
		parent::__construct( $transport_context );
	}

	/**
	 * Hydrate deferred tools on demand before handing the request to HttpTransport.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request The REST request.
	 * @return \WP_REST_Response
	 */
	public function handle_request( \WP_REST_Request $request ): \WP_REST_Response {
		$server = $this->request_handler->get_transport_context()->mcp_server;
		$this->hydrateForRequest( $server, $request );

		return parent::handle_request( $request );
	}

	/**
	 * Register only the tools required by the incoming MCP JSON-RPC request.
	 *
	 * @param McpServer                              $server  The server handling the request.
	 * @param \WP_REST_Request<array<string, mixed>> $request The HTTP request.
	 */
	private function hydrateForRequest( McpServer $server, \WP_REST_Request $request ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches SpacePress PHP runtime camelCase convention.
		$server_id = $server->get_server_id();
		if ( empty( self::$pending[ $server_id ] ) || 'POST' !== strtoupper( $request->get_method() ) ) {
			return;
		}

		$decoded = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $decoded ) ) {
			return;
		}

		// Hydrate only tool methods: `tools/list` hydrates all queued tools and `tools/call`
		// hydrates selectively. All other methods (`initialize`, `ping`, `server/discover`,
		// notifications, resources, prompts, unknown/malformed) pass through unhydrated.
		$messages = array_is_list( $decoded ) ? $decoded : array( $decoded );
		foreach ( $messages as $message ) {
			if ( ! is_array( $message ) ) {
				continue;
			}
			$method = is_string( $message['method'] ?? null ) ? $message['method'] : null;
			if ( 'tools/list' === $method ) {
				self::hydrate( $server );

				return;
			}
			if ( 'tools/call' === $method ) {
				$called = is_array( $message['params'] ?? null ) && is_string( $message['params']['name'] ?? null )
					? $message['params']['name']
					: null;
				self::hydrate( $server, $called );
			}
		}
	}

	/**
	 * Register queued abilities onto the server's component registry.
	 *
	 * When `$only_tool` is given and no `mcp_adapter_tool_name` filter can rename tools,
	 * only the matching ability is registered so a direct `tools/call` avoids projecting
	 * unrelated tools.
	 *
	 * @param McpServer $server    The MCP server instance.
	 * @param ?string   $only_tool Optional MCP tool name for single-tool hydration.
	 */
	public static function hydrate( McpServer $server, ?string $only_tool = null ): void {
		$server_id = $server->get_server_id();
		$queued    = self::$pending[ $server_id ] ?? array();
		if ( array() === $queued ) {
			return;
		}

		$to_register = array();
		if ( null !== $only_tool && '' !== $only_tool && ! has_filter( 'mcp_adapter_tool_name' ) ) {
			$remaining = array();
			foreach ( $queued as $ability_name ) {
				if ( self::toolName( $ability_name ) === $only_tool ) {
					$to_register[] = $ability_name;
				} else {
					$remaining[] = $ability_name;
				}
			}
			if ( array() === $to_register ) {
				return;
			}
			if ( array() === $remaining ) {
				unset( self::$pending[ $server_id ] );
			} else {
				self::$pending[ $server_id ] = $remaining;
			}
		} else {
			$to_register = $queued;
			unset( self::$pending[ $server_id ] );
		}

		if ( self::hasPublicRegisterTools( $server ) ) {
			$server->register_tools( $to_register );

			return;
		}

		$property = self::registryProperty();
		if ( null === $property ) {
			return;
		}

		$registry = $property->getValue( $server );
		if ( is_object( $registry ) && self::hasPublicRegisterTools( $registry ) ) {
			$registry->register_tools( $to_register );
		}
	}

	/**
	 * Whether a class or object exposes a public `register_tools()` method.
	 *
	 * @param object|string $target Class name or object instance.
	 */
	private static function hasPublicRegisterTools( object|string $target ): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches SpacePress PHP runtime camelCase convention.
		if ( ! method_exists( $target, 'register_tools' ) ) {
			return false;
		}
		try {
			return ( new \ReflectionMethod( $target, 'register_tools' ) )->isPublic();
		} catch ( \ReflectionException ) {
			return false;
		}
	}

	/**
	 * Resolve the MCP tool name corresponding to a WordPress ability name.
	 */
	private static function toolName( string $ability_name ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches SpacePress PHP runtime camelCase convention.
		if ( class_exists( McpNameSanitizer::class ) ) {
			$sanitized = McpNameSanitizer::sanitize_name( $ability_name );
			if ( is_string( $sanitized ) ) {
				return $sanitized;
			}
		}

		return str_replace( '/', '-', $ability_name );
	}

	/**
	 * Probe McpServer::$component_registry once per process.
	 */
	private static function registryProperty(): ?\ReflectionProperty { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches SpacePress PHP runtime camelCase convention.
		if ( self::$probed_registry ) {
			return self::$registry_property;
		}
		self::$probed_registry = true;

		try {
			$class = new \ReflectionClass( McpServer::class );
			if ( ! $class->hasProperty( 'component_registry' ) ) {
				return null;
			}
			$property = $class->getProperty( 'component_registry' );
			$type     = $property->getType();
			if ( $type instanceof \ReflectionNamedType && ! $type->isBuiltin() ) {
				$registry_class = $type->getName();
				if ( ! class_exists( $registry_class ) || ! self::hasPublicRegisterTools( $registry_class ) ) {
					return null;
				}
			}
			self::$registry_property = $property;
		} catch ( \ReflectionException ) {
			self::$registry_property = null;
		}

		return self::$registry_property;
	}

	/**
	 * Whether the current WP-CLI invocation is an `mcp-adapter` subcommand.
	 */
	private static function isMcpCliCommand(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches SpacePress PHP runtime camelCase convention.
		if ( ! defined( 'WP_CLI' ) || ! constant( 'WP_CLI' ) ) {
			return false;
		}
		if ( class_exists( '\WP_CLI' ) && method_exists( '\WP_CLI', 'get_runner' ) ) {
			$runner = \WP_CLI::get_runner();
			if ( is_object( $runner ) && isset( $runner->arguments[0] ) && 'mcp-adapter' === $runner->arguments[0] ) {
				return true;
			}
		}

		return false;
	}
}
