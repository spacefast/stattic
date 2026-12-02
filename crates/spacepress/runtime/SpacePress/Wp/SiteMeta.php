<?php

declare(strict_types=1);

namespace SpacePress\Wp;

/**
 * `defineConfig({ meta })`: the site's public identity. It is what anyone may see, even on a private
 * Space, so it renders on the sign-in screen as well as on pages. The title and description are the
 * defaults a page's own `metadata` overrides (`AppRouter::head`); the favicon replaces WordPress's site
 * icon tags unless the owner set a Site Icon; the Open Graph image is the default card for pages
 * that set none.
 */
final class SiteMeta {

	/** @var array<string, mixed> */
	private static array $meta = array();

	public static function register( Plugin $plugin ): void {
		self::$meta = $plugin->schema->meta();
		if ( array() === self::$meta ) {
			return;
		}
		// The owner's Site Title and Tagline win; the config fills them while they are empty.
		if ( is_string( self::$meta['title'] ?? null ) ) {
			add_filter( 'option_blogname', static fn ( $value ) => '' === $value || false === $value ? self::$meta['title'] : $value );
		}
		if ( is_string( self::$meta['description'] ?? null ) ) {
			add_filter( 'option_blogdescription', static fn ( $value ) => '' === $value || false === $value ? self::$meta['description'] : $value );
		}
		if ( null !== self::url( 'favicon' ) ) {
			foreach ( array( 'wp_head', 'login_head', 'admin_head' ) as $hook ) {
				add_action( $hook, array( self::class, 'favicon' ), 98 );
			}
		}
	}

	/**
	 * The site metadata defaults merged below every route's own (`AppRouter::head` takes them first).
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		$out = array();
		// The site title is a default title (`{ default }`): a layout's `title.template` doesn't wrap it.
		// It is the Site Title WordPress holds, so an owner's rename in Settings reaches page heads.
		if ( is_string( self::$meta['title'] ?? null ) && '' !== self::$meta['title'] ) {
			$out['title'] = array( 'default' => get_bloginfo( 'name' ) );
		}
		if ( is_string( self::$meta['description'] ?? null ) && '' !== self::$meta['description'] ) {
			$out['description'] = self::$meta['description'];
		}
		$image = self::url( 'ogImage' );
		if ( null !== $image ) {
			$out['openGraph'] = array( 'image' => $image );
		}

		return $out;
	}

	/**
	 * A resolved image's URL: an `https://` URL as written, a `public/` file by its site path, or an
	 * app asset's URL in the app plugin. Null when the image isn't set.
	 */
	public static function url( string $key ): ?string {
		$image = self::$meta[ $key ] ?? null;
		if ( ! is_array( $image ) || ! is_string( $image['url'] ?? null ) ) {
			return null;
		}
		return match ( $image['kind'] ?? null ) {
			'url'    => str_starts_with( $image['url'], 'https://' ) ? $image['url'] : null,
			'public' => str_starts_with( $image['url'], '/' ) ? $image['url'] : null,
			'asset'  => is_string( $image['asset'] ?? null ) ? \SpacePress\Assets::url( $image['asset'] ) : null,
			default  => null,
		};
	}

	/** The favicon `<link>`, unless the owner chose a Site Icon in WordPress, which then prints its own. */
	public static function favicon(): void {
		if ( has_site_icon() ) {
			return;
		}
		$url = self::url( 'favicon' );
		if ( null === $url ) {
			return;
		}
		if ( str_starts_with( $url, '/' ) ) {
			$plugin = Runtime::plugin();
			$url    = ( null !== $plugin ? PublicFiles::url( $plugin, $url ) : null ) ?? home_url( $url );
		}
		echo '<link rel="icon" href="' . esc_url( $url ) . "\">\n";
	}
}
