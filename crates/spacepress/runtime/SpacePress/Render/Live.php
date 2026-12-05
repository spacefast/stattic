<?php

declare(strict_types=1);

namespace SpacePress\Render;

use SpacePress\Html;

/**
 * `<Live>` regions (docs/decisions/2026-11-14-live-regions.md). A page renders each region through
 * {@see region()}: in a normal render that is the region's markup inside a marked element; when the
 * subscription endpoint renders one region of the page ({@see capture()}), it also records the
 * route's reads, the region's HTML, and whether anything in it depends on data SpacePress can't count
 * ({@see unseen()}), so the endpoint can answer "not modified" by counter only when that is safe.
 */
final class Live {

	/** @var ?array{id: string, html: ?string, reads: array, unseen: bool, found: bool} the region the endpoint asked for */
	private static ?array $capture = null;

	/** @var ?array{regions: array<string, array{string, string}>, notices: array<string, true>} */
	private static ?array $page = null;

	/** @var list<string> region ids this page rendered, for the browser module */
	private static array $rendered = array();

	/**
	 * A `<Live>` region: its children rendered now, in an element the browser keeps current. In a
	 * page's own render the element also carries the region's first answer for the subscription
	 * (`data-sp-live-seed`). The browser checks the displayed HTML on its first subscription request
	 * and uses the recorded kinds to react to later change notices.
	 */
	public static function region( string $id, \Closure $render ): Html {
		if ( null !== self::$capture ) {
			if ( self::$capture['found'] ) {
				return Html::raw( '' );
			}
			$html = Html::child( $render() );
			if ( self::$capture['id'] === $id ) {
				self::$capture['html']  = $html;
				self::$capture['found'] = true;
			}

			return Html::element( 'div', array( 'data-sp-live' => $id ), Html::raw( $html ) );
		}
		self::$rendered[] = $id;
		$html             = Html::child( $render() );
		if ( null === self::$page ) {
			return Html::element( 'div', array( 'data-sp-live' => $id ), Html::raw( $html ) );
		}
		// Later parts of the route can record dependencies (e.g. the comments notice).
		// Fill this attribute once the entire page has rendered.
		try {
			$marker = bin2hex( random_bytes( 16 ) );
		} catch ( \Random\RandomException ) {
			return Html::element( 'div', array( 'data-sp-live' => $id ), Html::raw( $html ) );
		}
		self::$page['regions'][ ' data-sp-live-seed="' . $marker . '"' ] = array( $id, $html );

		return Html::element(
			'div',
			array(
				'data-sp-live'      => $id,
				'data-sp-live-seed' => $marker,
			),
			Html::raw( $html )
		);
	}

	/** Render the HTTP page once and seed its regions from the exact HTML and reads it produced. */
	public static function page( \SpacePress\Db $db, ?\SpacePress\Viewer $viewer, callable $render, ?array &$reads = null, ?array &$also = null ): array {
		$previous   = self::$page;
		self::$page = null === $viewer ? null : array(
			'regions' => array(),
			'notices' => array(),
		);
		try {
			[$head, $body] = Reads::during( $render, $reads, $also );
			if ( null === $viewer || array() === self::$page['regions'] ) {
				return array( $head, $body );
			}
			$url   = (string) ( $_SERVER['REQUEST_URI'] ?? '/' );
			$url   = rtrim( preg_replace( '~([?&])_flash=[0-9a-f]+(&|$)~', '$1', $url ) ?? $url, '?&' );
			$attrs = array_fill_keys( array_keys( self::$page['regions'] ), '' );
			$seeds = $attrs;
			if ( \SpacePress\Live\Module::validPageUrl( $url ) ) {
				$kinds   = array_keys( $reads );
				$notices = array_keys( self::$page['notices'] );
				foreach ( self::$page['regions'] as $attr => [$id, $html] ) {
					// The endpoint renders nested regions without their browser seed attributes.
					$seed           = \SpacePress\Live\Module::pageSeed( $db, $viewer, $url, $id, strtr( $html, $attrs ), $kinds, $notices );
					$seeds[ $attr ] = ' data-sp-live-seed="' . Html::escape( (string) json_encode( $seed, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES ) ) . '"';
				}
			}

			return array( $head, strtr( $body, $seeds ) );
		} finally {
			self::$page = $previous;
		}
	}

	/**
	 * Records that the page being rendered for a region depends on $key, a change notice key that is
	 * not an app collection's (`wp:comments`): it goes back in the answer's `kinds`, so the browser
	 * asks again when a notice names it.
	 */
	public static function reads( string $key ): void {
		if ( null !== self::$capture ) {
			self::$capture['extra'][ $key ] = true;
		} elseif ( null !== self::$page ) {
			self::$page['notices'][ $key ] = true;
		}
	}

	/** Whether this render placed any `<Live>` region: the page loads the browser module. */
	public static function used(): bool {
		return array() !== self::$rendered;
	}

	/** Whether an active {@see capture()} has already located and rendered its target region. */
	public static function captured_found(): bool {
		return null !== self::$capture && true === ( self::$capture['found'] ?? false );
	}

	/**
	 * On a page with a `<Live>` region: the browser module, which imports the app's typed client
	 * (`@spacepress/client`) and patches only the targeted `[data-sp-live]` element in place when
	 * an answer changes, dynamically loading `@wordpress/interactivity-router` only when an update
	 * inserts a new interactive island or changes an island's `data-wp-context`. The client reads
	 * the REST root and a signed-in visitor's nonce the page prints for it; a signed-out page
	 * carries none and stays cacheable ({@see \SpacePress\Islands::clientData()}).
	 */
	public static function enqueue(): void {
		if ( array() === self::$rendered || ! function_exists( 'wp_register_script_module' ) || ! \SpacePress\Islands::registerClient() ) {
			return;
		}
		wp_register_script_module(
			'spacepress-live-region',
			plugins_url( 'sp/Render/client/live-region.js', \SpacePress\Wp\Runtime::file() ),
			array(
				array(
					'id'     => \SpacePress\Islands::CLIENT,
					'import' => 'static',
				),
				array(
					'id'     => '@wordpress/interactivity-router',
					'import' => 'dynamic',
				),
			),
			\SpacePress\Islands::runtimeVersion()
		);
		wp_enqueue_script_module( 'spacepress-live-region' );
		\SpacePress\Islands::useClient();
		// Ensure the page's router region is present if a live update inserts or re-contextualizes
		// an interactive island and needs `@wordpress/interactivity-router` to hydrate it.
		Navigation::used();
	}

	/**
	 * Marks the page being rendered for a region as depending on something the counters can't see
	 * (the clock, WordPress options, core queries): it is rendered and compared on every poll.
	 */
	public static function unseen(): void {
		// Anywhere in the route, like its reads: a page can read it above the region and pass it in.
		if ( null !== self::$capture ) {
			self::$capture['unseen'] = true;
		}
	}

	/**
	 * Runs $render (one render of a whole page) and returns what region $id rendered within it:
	 * its HTML, its own reads, whether it read anything unseen, and whether the page has it at all.
	 *
	 * @return array{html: ?string, reads: array, unseen: bool, found: bool}
	 */
	public static function capture( string $id, \Closure $render ): array {
		$previous      = self::$capture;
		self::$capture = array(
			'id'     => $id,
			'html'   => null,
			'reads'  => array(),
			'unseen' => false,
			'found'  => false,
			'extra'  => array(),
		);
		try {
			// The whole route's reads, not the region's alone: a page reads data above its `<Live>`
			// and passes it in (`const all = await notes.list(); <Live>{all.map(…)}</Live>`), and
			// those reads happen before the region renders. Counting more kinds than the region
			// shows only makes it re-render more often, never less safely.
			Reads::during( $render, $reads );
			self::$capture['reads'] = $reads;

			return array_diff_key( self::$capture, array( 'id' => true ) );
		} finally {
			self::$capture = $previous;
		}
	}
}
