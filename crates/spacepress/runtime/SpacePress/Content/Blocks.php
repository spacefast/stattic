<?php

declare(strict_types=1);

namespace SpacePress\Content;

use SpacePress\Html;
use SpacePress\JsArray;
use SpacePress\JsObject;
use SpacePress\Seam;
use SpacePress\Wp\Runtime;
use WP_HTML_Tag_Processor as Tags;

/**
 * Components in Markdown (docs/decisions/2026-11-13-components-in-markdown.md).
 *
 * A server component its file lists in `export const blocks = ["Callout"]` is one block in the
 * editor and one tag in a Markdown file:
 *
 *     <Callout type="warning" title="Heads up">
 *     Mind the **gap**.
 *     </Callout>
 *
 * is stored as
 *
 *     <!-- wp:<app>/callout {"type":"warning","title":"Heads up"} -->
 *     <!-- wp:paragraph --><p>Mind the <strong>gap</strong>.</p><!-- /wp:paragraph -->
 *     <!-- /wp:<app>/callout -->
 *
 * The tag's attributes are the block's attributes, typed by the component's props; what is between
 * the tags is Markdown, stored as the block's inner blocks, so the editor edits it as any content.
 * The block renders on the server through the component itself: its `children` are the inner
 * blocks, rendered. Writing the block back gives the same tag, so `spacepress sync` round-trips it.
 */
final class Blocks {

	/** Set while core's block renderer (the editor's preview) is answering. */
	private static bool $previewing = false;

	/** Set while it answers client/blocks.js, which edits the preview in place: text props are marked. */
	private static bool $marking = false;

	/** The four invisible characters a marked prop's path is spelled in, two bits each. */
	private const DIGITS = array( "\u{200B}", "\u{200C}", "\u{200D}", "\u{2060}" );

	/** @return array<string, array{tag: string, component: string, attributes: array<string, array>}> by block name */
	public static function all(): array {
		return Runtime::plugin()?->schema->contentBlocks() ?? array();
	}

	/** @return ?array{string, array} the block name and spec for a tag (`Callout`) */
	private static function by_tag( string $tag ): ?array {
		foreach ( self::all() as $name => $spec ) {
			if ( $spec['tag'] === $tag ) {
				return array( $name, $spec );
			}
		}
		return null;
	}

	/**
	 * init: each component block is a dynamic block, rendered by its component. In the editor,
	 * client/blocks.js edits it on its own preview: the server renders the component with each text
	 * prop marked (self::mark), the script turns the marks into `data-sp-edit*` attributes on the
	 * elements that show them, and a click there edits the prop in place. A block with `children`
	 * holds inner blocks, edited where the component places them.
	 */
	public static function register(): void {
		$blocks = self::all();
		if ( array() === $blocks ) {
			return;
		}
		add_filter(
			'rest_request_before_callbacks',
			static function ( mixed $response, array $handler, \WP_REST_Request $request ): mixed {
				self::$previewing = str_starts_with( $request->get_route(), '/wp/v2/block-renderer/' );
				self::$marking    = self::$previewing && ! empty( $request->get_param( 'spEdit' ) ) && current_user_can( 'edit_posts' );
				return $response;
			},
			10,
			3
		);
		add_action(
			'enqueue_block_editor_assets',
			static function () use ( $blocks ): void {
				$plugin        = Runtime::plugin();
				$react_islands = $plugin?->schema->reactIslands() ?? array();
				$specs         = array();
				foreach ( $blocks as $name => $spec ) {
					$react_ns       = is_string( $spec['reactIsland'] ?? null ) ? $spec['reactIsland'] : null;
					$specs[ $name ] = array(
						'tag'         => $spec['tag'],
						'attributes'  => self::attributes( $spec ),
						'fields'      => $spec['fields'] ?? array(),
						'required'    => $spec['required'] ?? array(),
						'children'    => ! empty( $spec['children'] ),
						'reactIsland' => $react_ns,
					);
					if ( null !== $react_ns && null !== $plugin && is_array( $react_islands[ $react_ns ] ?? null ) ) {
						$island = $react_islands[ $react_ns ];
						if ( function_exists( 'wp_register_script_module' ) ) {
							foreach ( is_array( $island['blockScripts'] ?? null ) ? $island['blockScripts'] : array() as $src ) {
								if ( ! is_string( $src ) || '' === $src ) {
									continue;
								}
								$handle = 'spacepress-block-editor-' . substr( md5( $name . '|' . $src ), 0, 12 );
								$url    = str_starts_with( $src, '/' )
									? ( \SpacePress\Wp\PublicFiles::script_url( $plugin, $src ) ?? home_url( $src ) )
									: $src;
								wp_register_script_module( $handle, $url, array(), null );
								wp_enqueue_script_module( $handle );
							}
						}
						if ( function_exists( 'wp_enqueue_style' ) ) {
							foreach ( is_array( $island['blockLinks'] ?? null ) ? $island['blockLinks'] : array() as $link ) {
								if ( ! is_array( $link ) || 'stylesheet' !== ( $link['rel'] ?? null ) || ! is_string( $link['href'] ?? null ) ) {
									continue;
								}
								$href = str_starts_with( $link['href'], '/' )
									? ( \SpacePress\Wp\PublicFiles::url( $plugin, $link['href'] ) ?? home_url( $link['href'] ) )
									: $link['href'];
								wp_enqueue_style( 'spacepress-block-editor-css-' . substr( md5( $href ), 0, 12 ), $href, array(), null );
							}
						}
					}
				}
				wp_enqueue_script( 'spacepress-inline', plugins_url( 'sp/Content/client/inline.js', \SpacePress\Wp\Runtime::file() ), array(), null, true );
				wp_enqueue_script( 'spacepress-content-blocks', plugins_url( 'sp/Content/client/blocks.js', \SpacePress\Wp\Runtime::file() ), array( 'spacepress-inline', 'wp-api-fetch', 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-element', 'wp-i18n', 'wp-url' ), null, true );
				wp_add_inline_script( 'spacepress-content-blocks', 'window.spContentBlocks = ' . wp_json_encode( (object) $specs ) . ';', 'before' );
			}
		);
		foreach ( $blocks as $name => $spec ) {
			if ( \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				continue;
			}
			register_block_type(
				$name,
				array(
					'title'           => $spec['tag'],
					'category'        => 'design',
					'attributes'      => self::attributes( $spec ),
					'supports'        => array( 'html' => false ),
					'render_callback' => static fn ( array $attrs, string $content ): string => self::render( $spec, $attrs, $content ),
				)
			);
		}
	}

	/**
	 * The attributes as the editor holds them. A choice prop the component may go without gets an empty
	 * choice, so the editor's select can show and return to "not set"; a choice it needs defaults to its
	 * first value, so the select shows what is saved. An empty string is an unset prop (self::props).
	 */
	private static function attributes( array $spec ): array {
		// `required` inside object schemas is SpacePress's check of a Markdown tag (self::fits) and the
		// editor's empty values, not WordPress's: core validates registered attributes on every render
		// and would drop a block stored before a field became required.
		$attributes = array_map( array( self::class, 'without_required' ), $spec['attributes'] );
		foreach ( $attributes as $key => $attribute ) {
			if ( ! isset( $attribute['enum'] ) ) {
				continue;
			}
			if ( in_array( $key, $spec['required'] ?? array(), true ) ) {
				$attributes[ $key ]['default'] = $attribute['enum'][0];
			} else {
				$attributes[ $key ]['enum'] = array( '', ...$attribute['enum'] );
			}
		}

		return $attributes;
	}

	/** A schema with every `required` list removed, nested ones too. */
	private static function without_required( array $schema ): array {
		unset( $schema['required'] );
		foreach ( array( 'items', 'properties' ) as $key ) {
			if ( isset( $schema[ $key ] ) && is_array( $schema[ $key ] ) ) {
				$schema[ $key ] = 'items' === $key ? self::without_required( $schema[ $key ] ) : array_map( array( self::class, 'without_required' ), $schema[ $key ] );
			}
		}

		return $schema;
	}

	/**
	 * A block's props, in the order they are stored: the attributes the component declares, without
	 * an empty string (the editor stores a cleared field as `""`), and a required choice the block
	 * doesn't store yet as its default.
	 *
	 * @return array<string, mixed>
	 */
	private static function props( array $spec, array $attrs ): array {
		$attributes = self::attributes( $spec );
		$props      = array();
		foreach ( $attrs as $key => $value ) {
			if ( isset( $attributes[ $key ] ) && null !== $value && '' !== $value ) {
				$props[ $key ] = $value;
			}
		}
		foreach ( $attributes as $key => $attribute ) {
			if ( ! array_key_exists( $key, $props ) && isset( $attribute['default'] ) ) {
				$props[ $key ] = $attribute['default'];
			}
		}

		return $props;
	}

	/** A stored list or object prop as the component reads it: a JavaScript array or object, by its schema. */
	private static function js( mixed $value, array $schema ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( 'array' === ( $schema['type'] ?? ( array_is_list( $value ) ? 'array' : 'object' ) ) ) {
			return new JsArray( array_map( static fn ( mixed $item ): mixed => self::js( $item, $schema['items'] ?? array() ), array_values( $value ) ) );
		}
		$object = array();
		foreach ( $value as $key => $member ) {
			$object[ (string) $key ] = self::js( $member, $schema['properties'][ $key ] ?? array() );
		}

		return new JsObject( $object );
	}

	/**
	 * The editor's preview: each text, media and link prop carries its path (`title`, `tiers.0.name`)
	 * in invisible characters, which client/inline.js reads off the rendered HTML to find the element
	 * that shows it. Text is wrapped (U+2063, the path, U+2062, the text, U+2064), so the script knows
	 * where it starts and ends; a URL is followed by its mark (U+2063, the path, U+2064), so it still
	 * starts with its scheme and passes the renderer's URL checks.
	 */
	private static function mark( mixed $value, array $field, string $path ): mixed {
		$kind = $field['kind'] ?? null;
		if ( is_string( $value ) && '' !== $value && in_array( $kind, array( 'text', 'media', 'url' ), true ) ) {
			$code = '';
			foreach ( str_split( $path ) as $byte ) {
				for ( $shift = 6; $shift >= 0; $shift -= 2 ) {
					$code .= self::DIGITS[ ( ord( $byte ) >> $shift ) & 3 ];
				}
			}
			return 'text' === $kind ? "\u{2063}{$code}\u{2062}{$value}\u{2064}" : "{$value}\u{2063}{$code}\u{2064}";
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$out = array();
		foreach ( $value as $key => $member ) {
			$inner       = 'list' === $kind ? ( $field['item'] ?? array() ) : ( $field['fields'][ $key ] ?? array() );
			$out[ $key ] = self::mark( $member, $inner, "$path.$key" );
		}

		return $out;
	}

	/** Whether `$content` starts with Gutenberg's saved top-level wrapper for this exact React island. */
	private static function is_saved_react_island( string $content, string $island_namespace ): bool {
		return 1 === preg_match(
			'/\A\s*<div\b[^>]*\bdata-sp-react-island="' . preg_quote( \SpacePress\Html::escape( $island_namespace ), '/' ) . '"/',
			$content
		);
	}

	/** The component, called with the block's attributes as props and its rendered inner blocks as `children`. */
	private static function render( array $spec, array $attrs, string $content ): string {
		// Tier 3 React 19 island block: when Gutenberg's `save()` already serialized static SSR HTML
		// into `post_content` (`data-sp-react-island="<namespace>"`), serve that HTML directly with
		// zero Node in production and enqueue the frontend hydration bundle (`hydrateRoot`).
		if ( is_string( $spec['reactIsland'] ?? null ) ) {
			\SpacePress\Islands::useReactIsland( $spec['reactIsland'] );
			if ( ! self::previewing() && self::is_saved_react_island( $content, $spec['reactIsland'] ) ) {
				return $content;
			}
		}
		$plugin   = Runtime::plugin();
		$function = $plugin?->schema->components()[ $spec['component'] ] ?? null;
		if ( null === $function ) {
			return '';
		}
		$plugin->app();
		$fn   = '\\SpacePressApp\\' . $function;
		$call = static function ( bool $marked ) use ( $spec, $attrs, $content, $fn ): string {
			$props = array();
			foreach ( self::props( $spec, $attrs ) as $key => $value ) {
				$value         = $marked ? self::mark( $value, $spec['fields'][ $key ] ?? array(), (string) $key ) : $value;
				$props[ $key ] = self::js( $value, $spec['attributes'][ $key ] ?? array() );
			}
			// The editor places the block's inner blocks where the component puts its children.
			$props['children'] = Html::raw( $marked && ! empty( $spec['children'] ) ? '<div data-sp-children=""></div>' : $content );

			return Html::child( Html::component( $fn( ... ), new JsObject( $props ) ) );
		};
		try {
			$html = $call( self::$marking );
		} catch ( \Throwable $error ) {
			// A component that uses a prop as a key (`ICONS[name]`) can't read a marked value: the
			// preview renders unmarked, and its props are edited in the sidebar.
			if ( ! self::$marking ) {
				throw $error;
			}
			$html = $call( false );
		}

		// The editor's preview (core's block renderer) puts the block's own box on the output's one
		// root element. Output with none (nothing, or bare text) or several gets one, so the block
		// can still be selected.
		if ( self::previewing() && self::roots( $html ) !== 1 ) {
			return '<div class="spacepress-block-preview">' . ( '' !== $html ? $html : esc_html( '<' . $spec['tag'] . ' />' ) ) . '</div>';
		}

		return $html;
	}

	/** Whether this is the block editor asking the server to render a block for its preview. */
	private static function previewing(): bool {
		return self::$previewing;
	}

	/** How many elements the HTML has at its top level; null if it has text there too. */
	private static function roots( string $html ): ?int {
		$tags = \WP_HTML_Processor::create_fragment( $html );
		if ( null === $tags ) {
			return null;
		}
		$roots = 0;
		$top   = null;
		while ( $tags->next_token() ) {
			$depth = $tags->get_current_depth();
			$top ??= $depth;
			if ( $depth !== $top ) {
				continue;
			}
			$type = $tags->get_token_type();
			if ( '#text' === $type && trim( $tags->get_modifiable_text() ) !== '' ) {
				return null;
			}
			if ( '#tag' === $type && ! $tags->is_tag_closer() ) {
				++$roots;
			}
		}

		return $roots;
	}

	// ------------------------------------------------------------------ Markdown ⇄ blocks

	/**
	 * Markdown → Markdown with each component tag replaced by a block-literal fence the converter
	 * stores verbatim, and the Markdown between the tags converted on its own. Tags must open and
	 * close on lines of their own.
	 *
	 * @param callable(string): string $convert Markdown to stored blocks
	 */
	public static function toBlocks( string $markdown, callable $convert ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( self::all() === array() || ! preg_match( '/^<[A-Z]/m', $markdown ) ) {
			return $convert( $markdown );
		}
		$lines = explode( "\n", $markdown );
		$out   = '';
		$text  = array();
		$fence = null;
		for ( $i = 0, $n = count( $lines ); $i < $n; $i++ ) {
			$line  = $lines[ $i ];
			$fence = Code::fence( $line, $fence );
			$open  = null === $fence ? self::open_tag( $line ) : null;
			if ( null === $open ) {
				$text[] = $line;
				continue;
			}
			[$tag, $attrs, $self_closing] = $open;
			$found                        = self::by_tag( $tag );
			if ( null === $found ) {
				throw new \SpacePress\HttpError( 422, 'invalid_input', "<$tag> isn't a block this site has; list it in its component file's `export const blocks`" );
			}
			[$name, $spec] = $found;
			$inner         = array();
			if ( ! $self_closing ) {
				$depth = 1;
				for ( $i++; $i < $n; $i++ ) {
					$fence  = Code::fence( $lines[ $i ], $fence );
					$nested = null === $fence ? self::open_tag( $lines[ $i ] ) : null;
					if ( null !== $nested && $nested[0] === $tag && ! $nested[2] ) {
						++$depth;
					}
					if ( null === $fence && 1 === preg_match( "#^ {0,3}</$tag>\\s*\$#", $lines[ $i ] ) && 0 === --$depth ) {
						break;
					}
					$inner[] = $lines[ $i ];
				}
				if ( 0 !== $depth && null !== $fence ) {
					throw new \SpacePress\HttpError( 422, 'invalid_input', "<$tag> holds a $fence code fence that is never closed: close it before </$tag>" );
				}
				if ( 0 !== $depth ) {
					throw new \SpacePress\HttpError( 422, 'invalid_input', "<$tag> is never closed: put </$tag> on a line of its own" );
				}
			}
			$out .= self::flush( $text, $convert );
			$text = array();
			$out .= self::block( $name, $spec, $attrs, self::toBlocks( implode( "\n", $inner ), $convert ) );
		}

		return $out . self::flush( $text, $convert );
	}

	/** @param list<string> $lines */
	private static function flush( array $lines, callable $convert ): string {
		$markdown = implode( "\n", $lines );
		return trim( $markdown ) === '' ? '' : $convert( $markdown );
	}

	/**
	 * A line that opens a component: `<Callout type="warning">` or `<Callout ... />`, alone on its
	 * line. Attribute values are double-quoted strings, `{true}`/`{false}`, `{number}`, or a list or
	 * object as JSON: `tiers={[{"name":"Pro"}]}`.
	 *
	 * @return ?\ArrayObject{0: string, 1: array<string, mixed>, 2: bool}
	 */
	private static function open_tag( string $line ): ?\ArrayObject {
		if ( 1 !== preg_match( '/^ {0,3}<([A-Z][A-Za-z0-9]*)/', $line, $m ) ) {
			return null;
		}
		$at    = strlen( $m[0] );
		$n     = strlen( $line );
		$attrs = array();
		while ( true ) {
			$space = strspn( $line, " \t", $at );
			$at   += $space;
			if ( 1 === preg_match( '/\G(\/?)>\s*$/', $line, $end, 0, $at ) ) {
				return new \ArrayObject( array( $m[1], $attrs, '/' === $end[1] ) );
			}
			if ( 0 === $space || 1 !== preg_match( '/\G[a-z][A-Za-z0-9]*/', $line, $key, 0, $at ) ) {
				return null;
			}
			$key = $key[0];
			$at += strlen( $key );
			if ( '=' !== ( $line[ $at ] ?? '' ) ) {
				$attrs[ $key ] = true;
				continue;
			}
			++$at;
			if ( '"' === ( $line[ $at ] ?? '' ) ) {
				$close = strpos( $line, '"', $at + 1 );
				if ( false === $close ) {
					return null;
				}
				$attrs[ $key ] = html_entity_decode( substr( $line, $at + 1, $close - $at - 1 ), ENT_QUOTES | ENT_HTML5 );
				$at            = $close + 1;
				continue;
			}
			if ( '{' !== ( $line[ $at ] ?? '' ) ) {
				return null;
			}
			// The expression runs to its matching `}`: braces inside JSON strings don't count.
			$depth  = 0;
			$string = false;
			for ( $i = $at; $i < $n; $i++ ) {
				$c = $line[ $i ];
				if ( $string ) {
					$i     += '\\' === $c ? 1 : 0;
					$string = '"' !== $c;
				} elseif ( '"' === $c ) {
					$string = true;
				} elseif ( '{' === $c ) {
					++$depth;
				} elseif ( '}' === $c && 0 === --$depth ) {
					break;
				}
			}
			if ( $i >= $n ) {
				return null;
			}
			$attrs[ $key ] = self::expression( $key, trim( substr( $line, $at + 1, $i - $at - 1 ) ) );
			$at            = $i + 1;
		}
	}

	/** The value of `key={expression}`: true, false, a number, or JSON for a list or an object. */
	private static function expression( string $key, string $source ): mixed {
		if ( 'true' === $source || 'false' === $source ) {
			return 'true' === $source;
		}
		if ( is_numeric( $source ) ) {
			return 0 + $source;
		}
		$value = json_decode( $source, true );
		if ( ( '[' === ( $source[0] ?? '' ) || '{' === ( $source[0] ?? '' ) ) && is_array( $value ) ) {
			return $value;
		}
		throw new \SpacePress\HttpError( 422, 'invalid_input', "$key={{$source}} isn't a value a block holds: use \"text\", {true}, {false}, a number, or a list or object as JSON" );
	}

	/** Whether a value fits an attribute's schema (string, number, boolean, array or object, nested). */
	private static function fits( mixed $value, array $schema ): bool {
		return match ( $schema['type'] ?? null ) {
			'string' => is_string( $value ) && ( ! isset( $schema['enum'] ) || in_array( $value, $schema['enum'], true ) ),
			'boolean' => is_bool( $value ),
			'number' => is_int( $value ) || is_float( $value ),
			'array' => is_array( $value ) && array_is_list( $value ) && array_reduce( $value, static fn ( bool $ok, mixed $item ): bool => $ok && self::fits( $item, $schema['items'] ?? array() ), true ),
			'object' => is_array( $value ) && ( array() === $value || ! array_is_list( $value ) ) && array_reduce(
				array_keys( $value ),
				static fn ( bool $ok, int|string $key ): bool => $ok && isset( $schema['properties'][ $key ] ) && ( null === $value[ $key ] || self::fits( $value[ $key ], $schema['properties'][ $key ] ) ),
				true
			) && array_reduce(
				// Every field the component needs is there and set.
				(array) ( $schema['required'] ?? array() ),
				static fn ( bool $ok, mixed $key ): bool => $ok && is_string( $key ) && isset( $value[ $key ] ),
				true
			),
			default => false,
		};
	}

	/** What a schema takes, for an error: `"note" | "warning"`, `number`, `a list`. */
	private static function takes( array $schema ): string {
		return match ( true ) {
			isset( $schema['enum'] ) => implode( ' | ', array_map( static fn ( $v ) => "\"$v\"", $schema['enum'] ) ),
			'array' === ( $schema['type'] ?? null ) => 'a list of ' . self::takes( $schema['items'] ?? array() ),
			'object' === ( $schema['type'] ?? null ) => 'an object with ' . implode( ', ', array_keys( $schema['properties'] ?? array() ) ) . ( array() === ( $schema['required'] ?? array() ) ? '' : ' (' . implode( ', ', (array) $schema['required'] ) . ' required)' ),
			default => (string) ( $schema['type'] ?? 'nothing' ),
		};
	}

	/** One component block: its attributes checked against the component's props, its content inside. */
	private static function block( string $name, array $spec, array $attrs, string $inner ): string {
		$tag = $spec['tag'];
		foreach ( $attrs as $key => $value ) {
			$type = $spec['attributes'][ $key ]['type'] ?? null;
			if ( null === $type ) {
				throw new \SpacePress\HttpError( 422, 'invalid_input', "<$tag> has no prop `$key`; it takes " . implode( ', ', array_keys( $spec['attributes'] ) ) );
			}
			if ( ! self::fits( $value, $spec['attributes'][ $key ] ) ) {
				throw new \SpacePress\HttpError( 422, 'invalid_input', "<$tag $key> takes " . self::takes( $spec['attributes'][ $key ] ) );
			}
		}
		foreach ( $spec['required'] ?? array() as $key ) {
			if ( ! array_key_exists( $key, $attrs ) ) {
				throw new \SpacePress\HttpError( 422, 'invalid_input', "<$tag> needs `$key`" );
			}
		}
		// serialize_block_attributes escapes `--`, `<`, `>` and `&`, so a value holding `} -->` can't end the comment.
		$comment = array() === $attrs ? '' : ' ' . serialize_block_attributes( $attrs );
		return "<!-- wp:$name$comment -->\n" . ( '' === $inner ? '' : rtrim( $inner, "\n" ) . "\n" ) . "<!-- /wp:$name -->\n\n";
	}

	/**
	 * Stored blocks → Markdown: each component block becomes its tag around its inner blocks'
	 * Markdown. Every other block goes through $produce.
	 *
	 * @param list<array> $blocks parsed blocks
	 * @param callable(string): string $produce stored blocks (with no component block) to Markdown
	 */
	public static function fromBlocks( array $blocks, callable $produce ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		$all   = self::all();
		$out   = array();
		$run   = array();
		$flush = static function () use ( &$run, &$out, $produce ): void {
			if ( array() !== $run ) {
				$markdown = trim( $produce( \SpacePress\Sync\Blocks::serialize( $run ) ) );
				if ( '' !== $markdown ) {
					$out[] = $markdown;
				}
				$run = array();
			}
		};
		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? null;
			if ( ! is_string( $name ) || ! isset( $all[ $name ] ) ) {
				if ( null !== $name || trim( (string) ( $block['innerHTML'] ?? '' ) ) !== '' ) {
					$run[] = $block;
				}
				continue;
			}
			$flush();
			$spec  = $all[ $name ];
			$attrs = '';
			foreach ( self::props( $spec, (array) ( $block['attrs'] ?? array() ) ) as $key => $value ) {
				$value  = self::complete( $value, $spec['attributes'][ $key ] ?? array() );
				$attrs .= ' ' . $key . match ( true ) {
					true === $value => '',
					is_bool( $value ) => '={false}',
					is_int( $value ) || is_float( $value ) => '={' . $value . '}',
					is_array( $value ) => '={' . wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . '}',
					default => '="' . htmlspecialchars( (string) $value, ENT_QUOTES | ENT_HTML5 ) . '"',
				};
			}
			$inner = trim( self::fromBlocks( $block['innerBlocks'] ?? array(), $produce ) );
			$out[] = '' === $inner ? "<{$spec['tag']}$attrs />" : "<{$spec['tag']}$attrs>\n$inner\n</{$spec['tag']}>";
		}
		$flush();

		return array() === $out ? '' : implode( "\n\n", $out ) . "\n";
	}

	/**
	 * Parsed blocks with every component block's attributes completed ({@see complete()}), as
	 * fromBlocks writes them; other blocks unchanged.
	 *
	 * @param list<array> $blocks parsed blocks
	 * @return list<array>
	 */
	public static function completed( array $blocks ): array {
		$all = self::all();
		foreach ( $blocks as $i => $block ) {
			$spec = $all[ $block['blockName'] ?? '' ] ?? null;
			if ( null !== $spec && is_array( $block['attrs'] ?? null ) ) {
				foreach ( $block['attrs'] as $key => $value ) {
					$blocks[ $i ]['attrs'][ $key ] = self::complete( $value, $spec['attributes'][ $key ] ?? array() );
				}
			}
			$blocks[ $i ]['innerBlocks'] = self::completed( $block['innerBlocks'] ?? array() );
		}

		return $blocks;
	}

	/**
	 * A stored value with each required field of its objects present: a block saved before a field
	 * became required (the sidebar used to remove a cleared field) is written back with that field's
	 * empty value, as the editor now stores it, so the tag is one a Markdown file can hold.
	 */
	private static function complete( mixed $value, array $schema ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( 'array' === ( $schema['type'] ?? null ) && array_is_list( $value ) ) {
			return array_map( static fn ( mixed $item ): mixed => self::complete( $item, $schema['items'] ?? array() ), $value );
		}
		if ( 'object' !== ( $schema['type'] ?? null ) ) {
			return $value;
		}
		foreach ( $value as $key => $member ) {
			$value[ $key ] = self::complete( $member, $schema['properties'][ $key ] ?? array() );
		}
		foreach ( (array) ( $schema['required'] ?? array() ) as $key ) {
			if ( is_string( $key ) && ! isset( $value[ $key ] ) ) {
				$value[ $key ] = self::blank( $schema['properties'][ $key ] ?? array() );
			}
		}

		return $value;
	}

	/** A schema's empty value, as client/inline.js `empty` makes it. */
	private static function blank( array $schema ): mixed {
		return match ( $schema['type'] ?? null ) {
			'number' => 0,
			'boolean' => false,
			'array' => array(),
			'object' => self::complete( array(), $schema ),
			default => isset( $schema['enum'] ) ? (string) ( $schema['enum'][0] ?? '' ) : '',
		};
	}

	/** Whether stored blocks hold a component block anywhere. */
	public static function has( array $blocks ): bool {
		$all = self::all();
		foreach ( $blocks as $block ) {
			if ( isset( $all[ $block['blockName'] ?? '' ] ) || self::has( $block['innerBlocks'] ?? array() ) ) {
				return true;
			}
		}
		return false;
	}
}
