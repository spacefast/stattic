<?php

declare(strict_types=1);

namespace SpacePress\Sync;

use SpacePress\HttpError;
use SpacePress\Vendor\WordPress\DataLiberation\DataFormatConsumer\BlocksWithMetadata;
use SpacePress\Vendor\WordPress\Markdown\MarkdownConsumer;
use SpacePress\Vendor\WordPress\Markdown\MarkdownProducer;
use WP_HTML_Tag_Processor as Tags;

/**
 * Markdown ⇄ Gutenberg blocks on the bundled WordPress php-toolkit (§5.2), whose HTML processing is core's
 * HTML API. Nothing here parses Markdown.
 *
 * Two measured properties shape it:
 *
 * 1. Markdown → blocks → Markdown is a fixed point, not an identity: the first pass may normalise, every
 *    later pass is byte-stable. Pull therefore returns the canonical Markdown, so a no-op sync stays one.
 * 2. Markdown can't carry every block. Before blocks flow out as Markdown they must survive the round trip
 *    as the same document (key()), else the record is refused rather than silently flattened.
 *
 * "The same document" is what the block editor reads, not the same bytes (key()). Heading ids are derived
 * from heading text, never stored, so editing a heading never strands a stale anchor. A fence language is
 * stored as the editor spells it (a `language-<x>` class), images as the editor writes the figure.
 */
final class Markdown {

	/** Blocks MarkdownProducer writes as Markdown syntax (table included; the round trip then judges it). */
	private const MARKDOWN_BLOCKS = array(
		'core/paragraph',
		'core/heading',
		'core/list',
		'core/list-item',
		'core/quote',
		'core/code',
		'core/image',
		'core/table',
		'core/separator',
	);

	/**
	 * Core container blocks whose inner blocks convert recursively to editable Markdown while preserving
	 * their outer wrapper markup and block attributes losslessly.
	 */
	private const CONTAINER_BLOCKS = array(
		'core/columns',
		'core/column',
		'core/buttons',
		'core/cover',
		'core/gallery',
		'core/group',
		'core/details',
		'core/media-text',
	);

	public static function toBlocks( string $markdown ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		$markdown = str_replace( array( "\r\n", "\r" ), "\n", $markdown );
		if ( trim( $markdown ) === '' ) {
			return '';
		}

		// Native serialized blocks (including core container blocks, core/html, core/embed, core/button,
		// styled blocks, and third-party/plugin blocks) already carry their editor delimiters.
		// Convert free Markdown around them and inside blank-line-delimited core container blocks.
		if ( str_contains( $markdown, '<!-- wp:' ) ) {
			// Examples inside code fences are text.
			$marker = '[spacepress-code-' . hash( 'sha256', $markdown ) . ']';
			$lines  = explode( "\n", $markdown );
			$fence  = null;
			foreach ( $lines as &$line ) {
				$next = \SpacePress\Content\Code::fence( $line, $fence );
				if ( null !== $fence && null !== $next || null === $fence && null === $next && 1 === preg_match( '/^(?: {4}|\t)/', $line ) ) {
					$line = str_replace( '<!--', $marker, $line );
				}
				$fence = $next;
			}
			unset( $line );
			$masked = preg_replace_callback( '/(`+)(?!`)([\s\S]*?)(?<!`)\1(?!`)/', static fn ( $m ) => str_replace( '<!--', $marker, $m[0] ), implode( "\n", $lines ) );
			$native = parse_blocks( $masked );
			if ( array_filter( $native, static fn ( array $block ): bool => null !== $block['blockName'] ) !== array() ) {
				return implode(
					'',
					array_map(
						static fn ( array $block ): string => null === $block['blockName']
						? self::toBlocks( str_replace( $marker, '<!--', $block['innerHTML'] ) )
						: serialize_block( self::hydrate_native_block( $block, $marker ) ),
						$native
					)
				);
			}
		}

		// A component tag (`<Callout>`) is the app's block; everything else is the toolkit's. A code
		// fence's words after its language (`title="…" {2,4}`) become its block's attributes.
		return \SpacePress\Content\Blocks::toBlocks(
			$markdown,
			static function ( string $md ): string {
				$stored = self::as_stored( self::consume( $md ) );
				$fences = \SpacePress\Content\Code::fences( $md );
				if ( array_filter( $fences ) === array() ) {
					return $stored;
				}

				return Blocks::serialize( \SpacePress\Content\Code::attach( Blocks::parse( $stored ), $fences ) );
			}
		);
	}

	/**
	 * Stored blocks → lossless Markdown.
	 *
	 * Plain prose blocks convert to Markdown; core container blocks (`core/columns`, `core/column`,
	 * `core/buttons`, `core/cover`, `core/gallery`, `core/group`, `core/details`, `core/media-text`)
	 * preserve their wrapper markup/attributes while converting their inner blocks to editable Markdown;
	 * `core/button`, `core/embed`, `core/html`, unknown/third-party blocks, and any block whose extra
	 * attributes would be lost by pure Markdown syntax are preserved losslessly as verbatim
	 * `<!-- wp:... -->` blocks.
	 */
	public static function fromBlocks( string $blocks ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		if ( trim( $blocks ) === '' ) {
			return '';
		}
		$parsed = Blocks::parse( $blocks );
		if ( \SpacePress\Content\Blocks::has( $parsed ) ) {
			// Component blocks are tags; the Markdown around and inside them is written as usual,
			// each run of other blocks through this same lossless conversion.
			$markdown = \SpacePress\Content\Blocks::fromBlocks( $parsed, static fn ( string $run ): string => self::fromBlocks( $run ) );
			// Compared with the blocks as written back: a required field a block saved before it was
			// required lacks is filled with its empty value, which is no loss.
			$expected = Blocks::serialize( \SpacePress\Content\Blocks::completed( $parsed ) );
			$lost     = self::first_loss( self::key( self::toBlocks( $markdown ) ), self::key( self::normalize_toolkit_markup( $expected ) ) );
			if ( null !== $lost ) {
				throw new HttpError( 422, 'not_representable', "$lost can't be written as Markdown; use *.html" );
			}

			return $markdown;
		}
		// Fast path: when every block is a plain Markdown block and the whole document round-trips
		// losslessly, return the exact pure-Markdown output.
		if ( self::unsupported( $parsed ) === null ) {
			$candidate = self::try_pure_markdown( $blocks );
			if ( null !== $candidate ) {
				return $candidate;
			}
		}

		// Mixed / rich / lossless path: convert plain Markdown blocks to Markdown, recurse into core
		// container blocks' inner blocks, and preserve styled or unknown blocks verbatim.
		$pieces = array();
		foreach ( $parsed as $block ) {
			$name = $block['blockName'] ?? null;
			if ( null === $name ) {
				$raw = trim( (string) ( $block['innerHTML'] ?? '' ) );
				if ( '' === $raw ) {
					continue;
				}
				$single    = serialize_block( $block );
				$candidate = self::try_pure_markdown( $single );
				$pieces[]  = null !== $candidate ? rtrim( $candidate, "\n" ) : $raw;
				continue;
			}
			if ( in_array( $name, self::MARKDOWN_BLOCKS, true ) ) {
				$single    = serialize_block( $block );
				$candidate = self::try_pure_markdown( $single );
				$pieces[]  = null !== $candidate ? rtrim( $candidate, "\n" ) : trim( $single );
				continue;
			}
			if ( in_array( $name, self::CONTAINER_BLOCKS, true ) ) {
				$pieces[] = self::container_to_markdown( $block );
				continue;
			}
			// core/button, core/embed, core/html, and any unknown or third-party Gutenberg block.
			$pieces[] = trim( serialize_block( $block ) );
		}

		if ( array() === $pieces ) {
			return '';
		}
		$markdown = implode( "\n\n", $pieces ) . "\n";
		$reparsed = self::key( self::toBlocks( $markdown ) );
		if ( ! self::is_lossless( $reparsed, $blocks ) ) {
			// Fall back to verbatim serialization only if it passes the same losslessness check.
			$verbatim_pieces = array();
			foreach ( $parsed as $block ) {
				if ( null === ( $block['blockName'] ?? null ) && trim( (string) ( $block['innerHTML'] ?? '' ) ) === '' ) {
					continue;
				}
				$verbatim_pieces[] = trim( serialize_block( $block ) );
			}
			$verbatim = implode( "\n\n", $verbatim_pieces ) . "\n";
			$checked  = self::key( self::toBlocks( $verbatim ) );
			if ( self::is_lossless( $checked, $blocks ) ) {
				return $verbatim;
			}
			$lost = self::first_loss( $checked, self::key( $blocks ) ) ?? 'content';
			throw new HttpError( 422, 'not_representable', "$lost can't be written as Markdown; use *.html" );
		}

		return $markdown;
	}

	/**
	 * True when `$reparsed` preserves every block, attribute, and HTML token of `$original_blocks`
	 * (either directly against the stored blocks, or after respelling toolkit-format code/image blocks).
	 */
	private static function is_lossless( array $reparsed, string $original_blocks ): bool {
		if ( self::first_loss( $reparsed, self::key( $original_blocks ) ) === null ) {
			return true;
		}

		return self::first_loss( $reparsed, self::key( self::normalize_toolkit_markup( $original_blocks ) ) ) === null;
	}

	/**
	 * Attempts to produce pure Markdown for `$blocks`, returning the canonical Markdown string only
	 * when the round trip through {@see toBlocks()} preserves every block, attribute, and HTML token.
	 */
	private static function try_pure_markdown( string $blocks ): ?string {
		try {
			// The producer ends on a blank line; a file ends on one newline. Both read back as the same blocks.
			// The producer also closes every quote with empty `> ` lines; the gate below proves dropping them is lossless.
			$markdown = rtrim( (string) preg_replace( '/(?:^>[> ]*\n)+(?=\n|\z)/m', '', self::produce( $blocks ) ), "\n" ) . "\n";
			$reparsed = self::key( self::toBlocks( $markdown ) );
			if ( self::is_lossless( $reparsed, $blocks ) ) {
				return $markdown;
			}
		} catch ( \Throwable ) {
			return null;
		}

		return null;
	}

	/**
	 * Converts a core container block (`core/group`, `core/columns`, `core/column`, `core/buttons`,
	 * `core/cover`, `core/gallery`, `core/details`, `core/media-text`) into a lossless hybrid block
	 * whose outer wrapper stays intact and whose inner blocks are editable Markdown.
	 */
	private static function container_to_markdown( array $block ): string {
		$verbatim = trim( serialize_block( $block ) );
		$inner    = $block['innerBlocks'] ?? array();
		$content  = $block['innerContent'] ?? array();
		if ( array() === $inner || array() === $content ) {
			return $verbatim;
		}
		$first_null = array_search( null, $content, true );
		$last_null  = null;
		foreach ( $content as $idx => $chunk ) {
			if ( null === $chunk ) {
				$last_null = $idx;
			}
		}
		if ( false === $first_null || null === $last_null ) {
			return $verbatim;
		}
		// Any non-whitespace HTML between inner blocks cannot be safely folded into one Markdown run.
		for ( $i = $first_null + 1; $i < $last_null; $i++ ) {
			if ( is_string( $content[ $i ] ) && trim( $content[ $i ] ) !== '' ) {
				return $verbatim;
			}
		}
		$open  = trim( implode( '', array_slice( $content, 0, $first_null ) ) );
		$close = trim( implode( '', array_slice( $content, $last_null + 1 ) ) );
		if ( '' === $open || '' === $close ) {
			return $verbatim;
		}
		$inner_md = trim( self::fromBlocks( Blocks::serialize( $inner ) ), "\n" );
		if ( '' === $inner_md ) {
			return $verbatim;
		}
		$name      = (string) $block['blockName'];
		$short     = str_starts_with( $name, 'core/' ) ? substr( $name, 5 ) : $name;
		$attrs     = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$attr_json = array() === $attrs ? '' : ' ' . serialize_block_attributes( $attrs );
		$candidate = "<!-- wp:{$short}{$attr_json} -->\n{$open}\n\n{$inner_md}\n\n{$close}\n<!-- /wp:{$short} -->";
		// Verify this container representation round-trips losslessly; otherwise fall back verbatim.
		$reparsed = self::key( self::toBlocks( $candidate ) );
		if ( ! self::is_lossless( $reparsed, $verbatim ) ) {
			return $verbatim;
		}

		return $candidate;
	}

	/**
	 * Restores masked code-comment markers inside a parsed native block and hydrates any blank-line-
	 * delimited Markdown inside supported core container blocks back into Gutenberg `innerBlocks`.
	 */
	private static function hydrate_native_block( array $block, string $marker ): array {
		$name = $block['blockName'] ?? null;
		if ( ! is_string( $name ) || ! in_array( $name, self::CONTAINER_BLOCKS, true ) ) {
			return self::restore_marker_recursive( $block, $marker );
		}
		// Recursively hydrate existing nested blocks inside supported containers.
		$existing_inner = array();
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			$existing_inner[] = self::hydrate_native_block( $child, $marker );
		}
		$chunks = $block['innerContent'] ?? array();
		if ( array() === $chunks ) {
			return self::restore_marker_in_block( $block, $existing_inner, $marker );
		}
		[$open_re, $close_re] = self::container_wrapper_patterns( $name );
		$new_content          = array();
		$new_inner            = array();
		$child_index          = 0;
		$total_chunks         = count( $chunks );
		$changed              = false;

		foreach ( $chunks as $idx => $chunk ) {
			if ( null === $chunk ) {
				$new_content[] = null;
				if ( isset( $existing_inner[ $child_index ] ) ) {
					$new_inner[] = $existing_inner[ $child_index ];
				}
				++$child_index;
				continue;
			}
			$is_first = 0 === $idx;
			$is_last  = $idx === $total_chunks - 1;
			if ( $is_first && $is_last ) {
				// No nested <!-- wp:... --> blocks were present; split wrapper-open + \n\n + Markdown + \n\n + wrapper-close.
				if ( preg_match( $open_re, $chunk, $om ) === 1 ) {
					$after_open = substr( $chunk, strlen( $om[1] ) );
					if ( str_starts_with( $after_open, "\n\n" ) && preg_match( $close_re, $after_open, $cm, PREG_OFFSET_CAPTURE ) === 1 ) {
						$before_close = substr( $after_open, 2, (int) $cm[1][1] - 2 );
						if ( str_ends_with( $before_close, "\n\n" ) ) {
							$md_body = trim( substr( $before_close, 0, -2 ), "\n" );
							if ( '' !== trim( $md_body ) ) {
								$parsed_sub = self::parse_inner_markdown( str_replace( $marker, '<!--', $md_body ) );
								if ( array() !== $parsed_sub ) {
									$new_content[] = str_replace( $marker, '<!--', $om[1] );
									foreach ( $parsed_sub as $i => $sub ) {
										if ( $i > 0 ) {
											$new_content[] = "\n\n";
										}
										$new_content[] = null;
										$new_inner[]   = $sub;
									}
									$new_content[] = str_replace( $marker, '<!--', $cm[1][0] );
									$changed       = true;
									continue;
								}
							}
						}
					}
				}
				$new_content[] = str_replace( $marker, '<!--', $chunk );
				continue;
			}
			if ( $is_first ) {
				if ( preg_match( $open_re, $chunk, $om ) === 1 ) {
					$tail = substr( $chunk, strlen( $om[1] ) );
					if ( str_starts_with( $tail, "\n\n" ) && str_ends_with( $tail, "\n\n" ) ) {
						$md_body = trim( $tail, "\n" );
						if ( '' !== trim( $md_body ) ) {
							$parsed_sub = self::parse_inner_markdown( str_replace( $marker, '<!--', $md_body ) );
							if ( array() !== $parsed_sub ) {
								$new_content[] = str_replace( $marker, '<!--', $om[1] );
								foreach ( $parsed_sub as $i => $sub ) {
									if ( $i > 0 ) {
										$new_content[] = "\n\n";
									}
									$new_content[] = null;
									$new_inner[]   = $sub;
								}
								$new_content[] = "\n\n";
								$changed       = true;
								continue;
							}
						}
					}
				}
				$new_content[] = str_replace( $marker, '<!--', $chunk );
				continue;
			}
			if ( $is_last ) {
				if ( preg_match( $close_re, $chunk, $cm, PREG_OFFSET_CAPTURE ) === 1 ) {
					$head = substr( $chunk, 0, (int) $cm[1][1] );
					if ( str_starts_with( $head, "\n\n" ) && str_ends_with( $head, "\n\n" ) ) {
						$md_body = trim( $head, "\n" );
						if ( '' !== trim( $md_body ) ) {
							$parsed_sub = self::parse_inner_markdown( str_replace( $marker, '<!--', $md_body ) );
							if ( array() !== $parsed_sub ) {
								$new_content[] = "\n\n";
								foreach ( $parsed_sub as $i => $sub ) {
									if ( $i > 0 ) {
										$new_content[] = "\n\n";
									}
									$new_content[] = null;
									$new_inner[]   = $sub;
								}
								$new_content[] = str_replace( $marker, '<!--', $cm[1][0] );
								$changed       = true;
								continue;
							}
						}
					}
				}
				$new_content[] = str_replace( $marker, '<!--', $chunk );
				continue;
			}
			// Middle chunk between two nested native blocks: require blank lines on both sides.
			if ( str_starts_with( $chunk, "\n\n" ) && str_ends_with( $chunk, "\n\n" ) ) {
				$md_body = trim( $chunk, "\n" );
				if ( '' !== trim( $md_body ) ) {
					$parsed_sub = self::parse_inner_markdown( str_replace( $marker, '<!--', $md_body ) );
					if ( array() !== $parsed_sub ) {
						$new_content[] = "\n\n";
						foreach ( $parsed_sub as $i => $sub ) {
							if ( $i > 0 ) {
								$new_content[] = "\n\n";
							}
							$new_content[] = null;
							$new_inner[]   = $sub;
						}
						$new_content[] = "\n\n";
						$changed       = true;
						continue;
					}
				}
			}
			$new_content[] = str_replace( $marker, '<!--', $chunk );
		}

		if ( ! $changed ) {
			return self::restore_marker_in_block( $block, $existing_inner, $marker );
		}
		$block['innerBlocks']  = $new_inner;
		$block['innerContent'] = $new_content;
		$block['innerHTML']    = implode( '', array_filter( $new_content, 'is_string' ) );

		return $block;
	}

	/** Restores `$marker` back to `<!--` recursively inside an opaque block subtree without hydrating Markdown. */
	private static function restore_marker_recursive( array $block, string $marker ): array {
		$inner = array();
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			$inner[] = self::restore_marker_recursive( $child, $marker );
		}

		return self::restore_marker_in_block( $block, $inner, $marker );
	}

	/** Restores `$marker` back to `<!--` inside a block's HTML strings without altering structure. */
	private static function restore_marker_in_block( array $block, array $inner_blocks, string $marker ): array {
		$block['innerBlocks'] = $inner_blocks;
		if ( is_string( $block['innerHTML'] ?? null ) ) {
			$block['innerHTML'] = str_replace( $marker, '<!--', $block['innerHTML'] );
		}
		if ( is_array( $block['innerContent'] ?? null ) ) {
			$block['innerContent'] = array_map(
				static fn ( mixed $chunk ): mixed => is_string( $chunk ) ? str_replace( $marker, '<!--', $chunk ) : $chunk,
				$block['innerContent']
			);
		}

		return $block;
	}

	/**
	 * Converts an inner Markdown string to parsed Gutenberg blocks, omitting whitespace-only freeform
	 * separators.
	 *
	 * @return list<array>
	 */
	private static function parse_inner_markdown( string $markdown ): array {
		$serialized = self::toBlocks( $markdown );
		if ( '' === trim( $serialized ) ) {
			return array();
		}

		return array_values(
			array_filter(
				Blocks::parse( $serialized ),
				static fn ( array $b ): bool => null !== ( $b['blockName'] ?? null ) || trim( (string) ( $b['innerHTML'] ?? '' ) ) !== ''
			)
		);
	}

	/**
	 * Returns `[openRegex, closeRegex]` capturing the opening and closing wrapper HTML of a core
	 * container block so inner Markdown sits strictly between them.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function container_wrapper_patterns( string $name ): array {
		$attrs = '(?:[^>"\']|"[^"]*"|\'[^\']*\')*';

		return match ( $name ) {
			'core/details' => array(
				'/\A(\s*<details\b' . $attrs . '>\s*<summary\b' . $attrs . '>[\s\S]*?<\/summary>)/i',
				'/(<\/details>\s*)\z/i',
			),
			'core/cover' => array(
				'/\A([\s\S]*?<div\b' . $attrs . 'class="[^"]*\bwp-block-cover__inner-container\b[^"]*"' . $attrs . '>)/i',
				'/(<\/div>\s*<\/div>\s*)\z/i',
			),
			'core/media-text' => array(
				'/\A([\s\S]*?<div\b' . $attrs . 'class="[^"]*\bwp-block-media-text__content\b[^"]*"' . $attrs . '>)/i',
				'/(<\/div>\s*<\/div>\s*)\z/i',
			),
			'core/gallery' => array(
				'/\A(\s*<figure\b' . $attrs . '>)/i',
				'/((?:<figcaption\b' . $attrs . '>[\s\S]*?<\/figcaption>\s*)?<\/figure>\s*)\z/i',
			),
			default => array(
				'/\A(\s*<[a-zA-Z][a-zA-Z0-9-]*(?:\s' . $attrs . ')?>)/s',
				'/(<\/[a-zA-Z][a-zA-Z0-9-]*>\s*)\z/s',
			),
		};
	}

	/**
	 * A post's content as Markdown for reading, exactly as WordPress shows it: the post is set up
	 * (setup_postdata), so get_the_ID() and every per-post check see it; then the whole the_content
	 * filter runs (blocks, shortcodes, embeds, and the filters membership and paywall plugins use to
	 * replace content for visitors who may not read it), and its HTML becomes Markdown. If anything
	 * in that rendering throws, the post shows nothing (never a partial or unfiltered body). The
	 * global post is restored afterwards.
	 *
	 * No HTML reaches the output: a `<` that would start a tag outside code is escaped, whether it
	 * came from markup (a custom HTML block) or from text (`&lt;script&gt;`). This is for reading;
	 * fromBlocks() is the sync format, written from stored markup and refusing what it can't carry.
	 */
	public static function renderPost( \WP_Post $subject ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		Blocks::boot();
		global $post;
		$previous = $post ?? null;
		$post     = $subject;
		setup_postdata( $subject );
		try {
			$html     = (string) apply_filters( 'the_content', (string) $subject->post_content );
			$markdown = trim( HtmlMarkdown::convert( $html ) );
		} catch ( \Throwable ) {
			$markdown = '';
		} finally {
			$post = $previous;
			if ( $previous instanceof \WP_Post ) {
				setup_postdata( $previous );
			} else {
				wp_reset_postdata();
			}
		}

		return '' === $markdown ? '' : self::escape_tags( $markdown ) . "\n";
	}

	/**
	 * Rendered HTML (a `sp/app/` page's own output) as Markdown for reading, with the same rule
	 * as renderPost(): no raw HTML reaches the output.
	 */
	public static function fromRenderedHtml( string $html ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		$markdown = trim( HtmlMarkdown::convert( $html ) );

		return '' === $markdown ? '' : self::escape_tags( $markdown ) . "\n";
	}

	/**
	 * `\<` for every `<` that a Markdown renderer could read as the start of raw HTML (a tag, a
	 * comment, a declaration), outside fenced code and code spans, where it is shown as written.
	 */
	private static function escape_tags( string $markdown ): string {
		$out   = array();
		$fence = null;
		foreach ( explode( "\n", $markdown ) as $line ) {
			if ( preg_match( '/^ {0,3}(`{3,}|~{3,})/', $line, $m ) === 1 ) {
				if ( null === $fence ) {
					$fence = $m[1];
				} elseif ( str_starts_with( ltrim( $line ), $fence ) && trim( ltrim( $line ), $fence[0] ) === '' ) {
					$fence = null;
				}
				$out[] = $line;
				continue;
			}
			if ( null !== $fence ) {
				$out[] = $line;
				continue;
			}
			$parts   = preg_split( '/((`+).+?\2)/', $line, -1, PREG_SPLIT_DELIM_CAPTURE );
			$escaped = '';
			for ( $i = 0, $n = count( $parts ); $i < $n; $i++ ) {
				if ( 0 === $i % 3 ) {
					$escaped .= (string) preg_replace( '/(?<!\\\\)<(?=[A-Za-z\/!?])/', '\\<', $parts[ $i ] );
				} elseif ( 1 === $i % 3 ) {
					$escaped .= $parts[ $i ];
				}
			}
			$out[] = $escaped;
		}

		return implode( "\n", $out );
	}

	/**
	 * The first block Markdown has no syntax for. The producer would fence such a block's raw markup
	 * (```block), which reads back but is not Markdown anyone can edit.
	 */
	private static function unsupported( array $blocks ): ?string {
		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? null;
			if ( null !== $name && ! in_array( $name, self::MARKDOWN_BLOCKS, true ) ) {
				return $name;
			}
			if ( ( $inner = self::unsupported( $block['innerBlocks'] ?? array() ) ) !== null ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure -- Keep the assignment and its test together.
				return $inner;
			}
		}

		return null;
	}

	/** The toolkit's own markup, derived heading ids included. */
	private static function consume( string $markdown ): string {
		Blocks::boot();
		try {
			return ( new MarkdownConsumer( $markdown ) )->consume()->get_block_markup();
		} catch ( \Throwable $e ) {
			throw new HttpError( 422, 'invalid_input', 'The Markdown could not be converted to blocks: ' . $e->getMessage() );
		}
	}

	private static function produce( string $blocks ): string {
		Blocks::boot();
		if ( str_contains( $blocks, 'language-' ) || str_contains( $blocks, '<!-- wp:code {' ) ) {
			$blocks = Blocks::serialize( array_map( self::fence_language( ... ), Blocks::parse( $blocks ) ) );
		}
		try {
			return ( new MarkdownProducer( new BlocksWithMetadata( $blocks, array() ) ) )->produce();
		} catch ( \Throwable $e ) {
			throw new HttpError( 422, 'not_representable', 'The blocks could not be written as Markdown: ' . $e->getMessage() );
		}
	}

	// ================================================================ the editor's spelling

	private static function as_stored( string $blocks ): string {
		if ( ! preg_match( '/<!-- wp:(heading|code|image)[ \n]/', $blocks ) ) {
			return $blocks;
		}

		return Blocks::serialize( array_map( static fn ( array $b ): array => self::store_block( $b, true ), Blocks::parse( $blocks ) ) );
	}

	/** Code/image blocks in the toolkit's own spelling, respelled as stored; one document either way. */
	private static function normalize_toolkit_markup( string $blocks ): string {
		if ( ! preg_match( '/<!-- wp:(code|image)[ \n]/', $blocks ) ) {
			return $blocks;
		}

		return Blocks::serialize( array_map( static fn ( array $b ): array => self::store_block( $b, false ), Blocks::parse( $blocks ) ) );
	}

	private static function store_block( array $block, bool $strip_heading_ids ): array {
		$block = match ( $block['blockName'] ?? null ) {
			'core/heading' => $strip_heading_ids ? self::strip_heading_id( $block ) : $block,
			'core/code' => self::store_code( $block ),
			'core/image' => self::store_image( $block ),
			default => $block,
		};
		$block['innerBlocks'] = array_map( static fn ( array $inner ): array => self::store_block( $inner, $strip_heading_ids ), $block['innerBlocks'] ?? array() );

		return $block;
	}

	private static function strip_heading_id( array $block ): array {
		if ( ! is_string( $html = $block['innerContent'][0] ?? null ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure -- Keep the assignment and its test together.
			return $block;
		}
		$tags = new Tags( $html );
		$id   = $tags->next_tag() ? $tags->get_attribute( 'id' ) : null;
		if ( is_string( $id ) ) {
			// The toolkit writes ` id="<slug>"`; cutting exactly those bytes leaves the editor's spelling.
			$spelled = ' id="' . $id . '"';
			$at      = strpos( $html, $spelled );
			if ( false !== $at && $at < (int) strpos( $html, '>' ) ) {
				$html = substr_replace( $html, '', $at, strlen( $spelled ) );
			} else {
				$tags->remove_attribute( 'id' );
				$html = $tags->get_updated_html();
			}
			$block['innerContent'][0] = $html;
			$block['innerHTML']       = $html;
		}

		return $block;
	}

	/** Core's code block has no `language` attribute; the editor keeps a `language-<x>` class. */
	private static function store_code( array $block ): array {
		$language = $block['attrs']['language'] ?? null;
		unset( $block['attrs']['language'] );
		if ( ! is_string( $language ) || '' === $language || ! is_string( $block['innerContent'][0] ?? null ) ) {
			return $block;
		}
		$class = 'language-' . $language;
		$tags  = new Tags( $block['innerContent'][0] );
		if ( ! $tags->next_tag( 'PRE' ) ) {
			return $block;
		}
		$tags->add_class( $class );
		$html                        = $tags->get_updated_html();
		$block['attrs']['className'] = $class;
		$block['innerContent'][0]    = $html;
		$block['innerHTML']          = $html;

		return $block;
	}

	/** The figure on one line, extra classes as `className`, an `alt` even when empty. */
	private static function store_image( array $block ): array {
		if ( ! is_string( $block['innerContent'][0] ?? null ) ) {
			return $block;
		}
		$html = (string) preg_replace( '/>\s+</', '><', trim( $block['innerContent'][0] ) );
		$tags = new Tags( $html );
		if ( ! $tags->next_tag( 'FIGURE' ) ) {
			return $block;
		}
		$classes = array_values( array_diff( iterator_to_array( $tags->class_list() ), array( 'wp-block-image' ) ) );
		if ( array() !== $classes ) {
			$block['attrs']['className'] = implode( ' ', $classes );
		}
		if ( $tags->next_tag( 'IMG' ) && $tags->get_attribute( 'alt' ) === null ) {
			$tags->set_attribute( 'alt', '' );
		}
		$html                     = "\n" . $tags->get_updated_html() . "\n";
		$block['innerContent'][0] = $html;
		$block['innerHTML']       = $html;

		return $block;
	}

	/**
	 * The `language` attribute the producer reads, from the class the editor keeps, followed by the
	 * fence's other words (`title="…" {2,4}`): the producer writes the attribute after the fence.
	 */
	private static function fence_language( array $block ): array {
		if ( ( $block['blockName'] ?? null ) === 'core/code' && ! isset( $block['attrs']['language'] ) ) {
			$language = preg_match( '/(?:^|\s)language-(\S+)/', (string) ( $block['attrs']['className'] ?? '' ), $m ) === 1 ? $m[1] : '';
			$info     = \SpacePress\Content\Code::info( $block['attrs'] ?? array() );
			if ( '' !== $language || '' !== $info ) {
				$block['attrs']['language'] = trim( ( '' === $language ? 'text' : $language ) . ' ' . $info );
			}
		}
		$block['innerBlocks'] = array_map( self::fence_language( ... ), $block['innerBlocks'] ?? array() );

		return $block;
	}

	// ================================================================ document key

	/**
	 * A block document as the editor reads it: two markups with the same key are one document. Left out is
	 * only what the editor treats as spelling: whitespace between delimiters, attribute order and text
	 * escaping, an `anchor` equal to the root id, a heading id equal to the derived one, `<b>`/`<strong>`
	 * and `<i>`/`<em>`, and in code `<br>` vs newline plus the one trailing newline a fence implies.
	 *
	 * @return list<array>
	 */
	public static function key( string $blocks ): array {
		Blocks::boot();
		$key = array();
		foreach ( Blocks::parse( $blocks ) as $block ) {
			if ( ( $node = self::block_key( $block ) ) !== null ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure -- Keep the assignment and its test together.
				$key[] = $node;
			}
		}

		return $key;
	}

	private static function block_key( array $block ): ?array {
		$children = $block['innerBlocks'] ?? array();
		$index    = 0;
		$inner    = array();
		foreach ( $block['innerContent'] ?? array() as $chunk ) {
			if ( is_string( $chunk ) ) {
				array_push( $inner, ...self::html_key( $chunk ) );
				continue;
			}
			$child = is_array( $children[ $index ] ?? null ) ? self::block_key( $children[ $index ] ) : null;
			++$index;
			if ( null !== $child ) {
				$inner[] = $child;
			}
		}
		$name = $block['blockName'] ?? null;
		if ( ! is_string( $name ) ) {
			return array() === $inner ? null : array(
				'block' => 'core/freeform',
				'attrs' => array(),
				'inner' => $inner,
			);
		}
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		// A component block's empty prop is an unset one (the editor stores a cleared field as "").
		if ( isset( \SpacePress\Content\Blocks::all()[ $name ] ) ) {
			$attrs = array_filter( $attrs, static fn ( mixed $value ): bool => '' !== $value && null !== $value );
		}
		$root = null;
		foreach ( $inner as $position => $token ) {
			if ( isset( $token['tag'] ) ) {
				$root = $position;
				break;
			}
		}
		$root_id = null === $root ? null : ( $inner[ $root ]['attrs']['id'] ?? null );
		if ( is_string( $root_id ) && ( $attrs['anchor'] ?? null ) === $root_id ) {
			unset( $attrs['anchor'] );
		}
		if ( 'core/heading' === $name && is_string( $root_id ) && $root_id === self::heading_id( (string) ( $block['innerHTML'] ?? '' ), $inner ) ) { // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve the existing comparison order.
			unset( $inner[ $root ]['attrs']['id'] );
		}
		if ( 'core/code' === $name ) {
			$inner = self::code_lines( $inner );
		}

		return array(
			'block' => $name,
			'attrs' => self::sorted( $attrs ),
			'inner' => $inner,
		);
	}

	/** @param list<array> $tokens */
	private static function code_lines( array $tokens ): array {
		$lines = array();
		foreach ( $tokens as $token ) {
			if ( ( $token['tag'] ?? null ) === 'BR' ) {
				$token = array(
					'token' => '#text',
					'text'  => "\n",
				);
			}
			$last = array_key_last( $lines );
			if ( null !== $last && ( $token['token'] ?? null ) === '#text' && ( $lines[ $last ]['token'] ?? null ) === '#text' ) {
				$lines[ $last ]['text'] .= $token['text'];
				continue;
			}
			$lines[] = $token;
		}
		foreach ( $lines as $position => $token ) {
			if ( ( $token['token'] ?? null ) === '#text' && str_ends_with( (string) $token['text'], "\n" )
				&& ( ( $lines[ $position + 1 ]['close'] ?? null ) === 'CODE' ) ) {
				$lines[ $position ]['text'] = substr( (string) $token['text'], 0, -1 );
			}
		}

		return $lines;
	}

	/** @return list<array> one chunk of a block's own HTML as tokens */
	private static function html_key( string $html ): array {
		$html = trim( $html );
		if ( '' === $html ) {
			return array();
		}
		$tokens = array();
		$tags   = new Tags( $html );
		while ( $tags->next_token() ) {
			$type = $tags->get_token_type();
			if ( '#tag' === $type ) {
				$tag = match ( $name = (string) $tags->get_tag() ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure -- Keep the assignment and its test together.
					'B' => 'STRONG',
					'I' => 'EM',
					default => $name,
				};
				if ( $tags->is_tag_closer() ) {
					$tokens[] = array( 'close' => $tag );
					continue;
				}
				$attributes = array();
				foreach ( $tags->get_attribute_names_with_prefix( '' ) ?? array() as $attribute ) {
					$attributes[ $attribute ] = $tags->get_attribute( $attribute );
				}
				ksort( $attributes, SORT_STRING );
				$tokens[] = array(
					'tag'   => $tag,
					'attrs' => $attributes,
				);
				continue;
			}
			$tokens[] = array(
				'token' => $type,
				'text'  => $tags->get_modifiable_text(),
			);
		}

		return $tokens;
	}

	/**
	 * The id Markdown gives a heading: the consumer slugs CommonMark text nodes (links, emphasis, image alt;
	 * not code spans or inline HTML). The cheap reading matches it unless the heading has an image or `<`
	 * in its text; then the toolkit itself answers.
	 *
	 * @param list<array> $tokens
	 */
	private static function heading_id( string $html, array $tokens ): string {
		$text = '';
		$code = 0;
		foreach ( $tokens as $token ) {
			if ( ( $token['tag'] ?? null ) === 'IMG' ) {
				return self::heading_id_by_toolkit( $html );
			}
			if ( ( $token['tag'] ?? null ) === 'CODE' ) {
				++$code;
			} elseif ( ( $token['close'] ?? null ) === 'CODE' ) {
				$code = max( 0, $code - 1 );
			} elseif ( ( $token['token'] ?? null ) === '#text' && 0 === $code ) {
				if ( str_contains( (string) $token['text'], '<' ) ) {
					return self::heading_id_by_toolkit( $html );
				}
				$text .= (string) $token['text'];
			}
		}

		return (string) preg_replace( '/[^a-z0-9]+/i', '-', trim( strtolower( $text ) ) );
	}

	private static function heading_id_by_toolkit( string $html ): string {
		try {
			$tags = new Tags( self::consume( self::produce( "<!-- wp:heading -->\n" . trim( $html ) . "\n<!-- /wp:heading -->" ) ) );
		} catch ( HttpError ) {
			return '';
		}
		while ( $tags->next_tag() ) {
			if ( preg_match( '/^H[1-6]$/', (string) $tags->get_tag() ) === 1 ) {
				$id = $tags->get_attribute( 'id' );

				return is_string( $id ) ? $id : '';
			}
		}

		return '';
	}

	/**
	 * The first block whose meaning the round trip lost, as "core/table", or null when everything the
	 * original says survives. Attributes compare one way: the round trip may spell out a default the
	 * original left implicit, never drop or change what it says.
	 */
	private static function first_loss( array $reparsed, array $original ): ?string {
		$context = null;
		foreach ( $original as $position => $node ) {
			$candidate = $reparsed[ $position ] ?? null;
			$name      = $node['block'] ?? $context ?? 'the document';
			if ( ! is_array( $candidate ) ) {
				return $name;
			}
			if ( ! isset( $node['block'] ) ) {
				if ( $candidate !== $node ) {
					return $name;
				}
				continue;
			}
			if ( ( $candidate['block'] ?? null ) !== $node['block'] ) {
				return $name;
			}
			foreach ( $node['attrs'] as $attr => $value ) {
				if ( ! array_key_exists( $attr, $candidate['attrs'] ) || $candidate['attrs'][ $attr ] !== $value ) {
					return $name;
				}
			}
			if ( count( $candidate['inner'] ) !== count( $node['inner'] ) ) {
				return $name;
			}
			foreach ( $node['inner'] as $i => $inner ) {
				if ( isset( $inner['block'] ) ) {
					if ( ( $lost = self::first_loss( array( $candidate['inner'][ $i ] ), array( $inner ) ) ) !== null ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure -- Keep the assignment and its test together.
						return $lost;
					}
				} elseif ( $candidate['inner'][ $i ] !== $inner ) {
					return $name;
				}
			}
		}

		return count( $reparsed ) === count( $original ) ? null : 'the document';
	}

	private static function sorted( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$value = array_map( self::sorted( ... ), $value );
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}

		return $value;
	}
}
