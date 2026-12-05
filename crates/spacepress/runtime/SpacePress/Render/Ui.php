<?php

declare(strict_types=1);

namespace SpacePress\Render;

use SpacePress\Html;
use SpacePress\Islands;
use SpacePress\Js;
use SpacePress\JsArray;
use SpacePress\JsObject;
use SpacePress\JsUndefined;
use SpacePress\Wp\Runtime;

/**
 * Dual-target `@spacepress/ui` / `spacepress/ui` primitives rendered in Server TSX:
 * zero-React SSR HTML + `@wordpress/interactivity` directives for Tabs, Disclosure,
 * Modal, CopyButton, and ThemeToggle.
 */
final class Ui {

	/** Interactivity store namespace shared by all built-in UI primitives. */
	public const NAMESPACE = 'spacepress/ui';

	/** Script module id registered for the UI interactivity store. */
	public const MODULE = '@spacepress/ui-interactivity';

	/** Whether this request rendered at least one built-in UI primitive. */
	private static bool $used = false;

	/** Monotonic counter for deterministic per-request element IDs. */
	private static int $seq = 0;

	/** Resets per-request state (used by tests). */
	public static function reset(): void {
		self::$used = false;
		self::$seq  = 0;
	}

	/** Whether this request rendered any built-in UI primitive. */
	public static function used(): bool {
		return self::$used;
	}

	/** Marks the UI runtime as needed and registers a footer fallback for non-AppRouter pages. */
	private static function mark_used(): void {
		self::$used    = true;
		static $hooked = false;
		if ( ! $hooked && function_exists( 'add_action' ) ) {
			$hooked = true;
			add_action( 'wp_footer', array( self::class, 'enqueue' ), 1 );
		}
	}

	/** Enqueues the zero-React `@wordpress/interactivity` UI store when any primitive rendered. */
	public static function enqueue(): void {
		if ( ! self::$used || ! function_exists( 'wp_register_script_module' ) ) {
			return;
		}
		wp_register_script_module(
			self::MODULE,
			plugins_url( 'sp/Render/client/ui.js', Runtime::file() ),
			array( '@wordpress/interactivity' ),
			Islands::runtimeVersion()
		);
		wp_enqueue_script_module( self::MODULE );
		if ( function_exists( 'wp_interactivity' ) ) {
			wp_interactivity()->add_client_navigation_support_to_script_module( self::MODULE );
		}
	}

	private static function next_id( string $prefix, ?string $explicit ): string {
		if ( null !== $explicit && '' !== $explicit ) {
			return $explicit;
		}
		++self::$seq;

		return 'sp-' . $prefix . '-' . self::$seq;
	}

	private static function str_prop( mixed $value, string $fallback = '' ): string {
		if ( null === $value || JsUndefined::Value === $value ) {
			return $fallback;
		}

		return is_string( $value ) ? $value : Js::str( $value );
	}

	private static function opt_str( mixed $value ): ?string {
		if ( null === $value || JsUndefined::Value === $value ) {
			return null;
		}
		$text = is_string( $value ) ? $value : Js::str( $value );

		return '' === $text ? null : $text;
	}

	private static function bool_prop( mixed $value, bool $fallback = false ): bool {
		if ( null === $value || JsUndefined::Value === $value ) {
			return $fallback;
		}

		return Js::truthy( $value );
	}

	private static function join_classes( string $base, ?string $extra ): string {
		return null === $extra ? $base : $base . ' ' . $extra;
	}

	private static function context_json( array $data ): string {
		return (string) Js::jsonStringify( new JsObject( $data ) );
	}

	/**
	 * Reads a field off a JsObject, stdClass, or PHP associative array.
	 */
	private static function field( mixed $obj, string $key ): mixed {
		if ( $obj instanceof JsObject ) {
			return $obj->p[ $key ] ?? null;
		}
		if ( is_array( $obj ) ) {
			return $obj[ $key ] ?? null;
		}
		if ( is_object( $obj ) && property_exists( $obj, $key ) ) {
			return $obj->$key;
		}

		return null;
	}

	/**
	 * `<Tabs items={[{ id, label, content }]} defaultTab? label? id? className? />`.
	 *
	 * @param array<string, mixed> $props
	 */
	public static function tabs( array $props ): Html {
		self::mark_used();
		$raw_items = $props['items'] ?? array();
		if ( $raw_items instanceof JsArray ) {
			$raw_items = $raw_items->a;
		}
		$items = array();
		if ( is_array( $raw_items ) ) {
			foreach ( $raw_items as $index => $item ) {
				$id      = self::str_prop( self::field( $item, 'id' ), (string) $index );
				$label   = self::str_prop( self::field( $item, 'label' ), $id );
				$content = self::field( $item, 'content' );
				$items[] = array(
					'id'      => $id,
					'label'   => $label,
					'content' => $content,
				);
			}
		}

		$base_id     = self::next_id( 'tabs', self::opt_str( $props['id'] ?? null ) );
		$default_tab = self::opt_str( $props['defaultTab'] ?? null );
		$active      = '' !== ( $items[0]['id'] ?? '' ) ? $items[0]['id'] : '';
		if ( null !== $default_tab ) {
			foreach ( $items as $item ) {
				if ( $item['id'] === $default_tab ) {
					$active = $default_tab;
					break;
				}
			}
		}

		$tab_buttons = array();
		$tab_panels  = array();
		foreach ( $items as $item ) {
			$tid           = $item['id'];
			$is_active     = $tid === $active;
			$button_id     = $base_id . '-tab-' . $tid;
			$panel_id      = $base_id . '-panel-' . $tid;
			$tab_buttons[] = Html::element(
				'button',
				array(
					'type'                        => 'button',
					'class'                       => 'sp-tabs-tab',
					'role'                        => 'tab',
					'id'                          => $button_id,
					'aria-controls'               => $panel_id,
					'aria-selected'               => $is_active ? 'true' : 'false',
					'tabindex'                    => $is_active ? '0' : '-1',
					'data-sp-tab-id'              => $tid,
					'data-wp-on--click'           => 'actions.selectTab',
					'data-wp-on--keydown'         => 'actions.onTabKeyDown',
					'data-wp-bind--aria-selected' => 'state.isTabSelected',
					'data-wp-bind--tabindex'      => 'state.tabIndex',
				),
				$item['label']
			);
			$panel_attrs   = array(
				'class'                => 'sp-tabs-panel',
				'role'                 => 'tabpanel',
				'id'                   => $panel_id,
				'aria-labelledby'      => $button_id,
				'data-sp-tab-panel'    => $tid,
				'data-wp-bind--hidden' => 'state.isTabHidden',
			);
			if ( ! $is_active ) {
				$panel_attrs['hidden'] = true;
			}
			$tab_panels[] = Html::element( 'div', $panel_attrs, $item['content'] );
		}

		$list_attrs = array(
			'class' => 'sp-tabs-list',
			'role'  => 'tablist',
		);
		$aria_label = self::opt_str( $props['label'] ?? null );
		if ( null !== $aria_label ) {
			$list_attrs['aria-label'] = $aria_label;
		}

		return Html::element(
			'div',
			array(
				'id'                  => $base_id,
				'class'               => self::join_classes( 'sp-tabs', self::opt_str( $props['className'] ?? null ) ),
				'data-wp-interactive' => self::NAMESPACE,
				'data-wp-context'     => self::context_json( array( 'active' => $active ) ),
			),
			Html::element( 'div', $list_attrs, ...$tab_buttons ),
			...$tab_panels
		);
	}

	/**
	 * `<Disclosure summary={...} defaultOpen? id? className?>{children}</Disclosure>`.
	 *
	 * @param array<string, mixed> $props
	 */
	public static function disclosure( array $props ): Html {
		self::mark_used();
		$base_id  = self::next_id( 'disclosure', self::opt_str( $props['id'] ?? null ) );
		$panel_id = $base_id . '-panel';
		$open     = self::bool_prop( $props['defaultOpen'] ?? null, false );

		$panel_attrs = array(
			'id'                   => $panel_id,
			'class'                => 'sp-disclosure-panel',
			'data-wp-bind--hidden' => 'state.disclosureHidden',
		);
		if ( ! $open ) {
			$panel_attrs['hidden'] = true;
		}

		return Html::element(
			'div',
			array(
				'id'                  => $base_id,
				'class'               => self::join_classes( 'sp-disclosure', self::opt_str( $props['className'] ?? null ) ),
				'data-wp-interactive' => self::NAMESPACE,
				'data-wp-context'     => self::context_json( array( 'open' => $open ) ),
			),
			Html::element(
				'button',
				array(
					'type'                        => 'button',
					'class'                       => 'sp-disclosure-trigger',
					'aria-expanded'               => $open ? 'true' : 'false',
					'aria-controls'               => $panel_id,
					'data-wp-on--click'           => 'actions.toggleDisclosure',
					'data-wp-bind--aria-expanded' => 'state.disclosureExpanded',
				),
				$props['summary'] ?? ''
			),
			Html::element( 'div', $panel_attrs, $props['children'] ?? null )
		);
	}

	/**
	 * `<Modal trigger={...} title? defaultOpen? closeLabel? id? className?>{children}</Modal>`.
	 *
	 * @param array<string, mixed> $props
	 */
	public static function modal( array $props ): Html {
		self::mark_used();
		$base_id     = self::next_id( 'modal', self::opt_str( $props['id'] ?? null ) );
		$title_id    = $base_id . '-title';
		$open        = self::bool_prop( $props['defaultOpen'] ?? null, false );
		$title       = self::opt_str( $props['title'] ?? null );
		$close_label = self::str_prop( $props['closeLabel'] ?? null, 'Close' );

		$backdrop_attrs = array(
			'class'                => 'sp-modal-backdrop',
			'role'                 => 'dialog',
			'aria-modal'           => 'true',
			'data-wp-bind--hidden' => 'state.modalHidden',
			'data-wp-on--click'    => 'actions.onModalBackdropClick',
		);
		if ( null !== $title ) {
			$backdrop_attrs['aria-labelledby'] = $title_id;
		} else {
			$backdrop_attrs['aria-label'] = 'Dialog';
		}
		if ( ! $open ) {
			$backdrop_attrs['hidden'] = true;
		}

		$header_children = array();
		if ( null !== $title ) {
			$header_children[] = Html::element(
				'h2',
				array(
					'id'    => $title_id,
					'class' => 'sp-modal-title',
				),
				$title
			);
		}
		$header_children[] = Html::element(
			'button',
			array(
				'type'              => 'button',
				'class'             => 'sp-modal-close',
				'aria-label'        => $close_label,
				'data-wp-on--click' => 'actions.closeModal',
			),
			"\u{00D7}"
		);

		return Html::element(
			'div',
			array(
				'id'                           => $base_id,
				'class'                        => self::join_classes( 'sp-modal', self::opt_str( $props['className'] ?? null ) ),
				'data-wp-interactive'          => self::NAMESPACE,
				'data-wp-context'              => self::context_json( array( 'open' => $open ) ),
				'data-wp-init'                 => 'callbacks.initModal',
				'data-wp-on-document--keydown' => 'actions.onModalKeyDown',
			),
			Html::element(
				'button',
				array(
					'type'                        => 'button',
					'class'                       => 'sp-modal-trigger',
					'aria-haspopup'               => 'dialog',
					'aria-expanded'               => $open ? 'true' : 'false',
					'data-wp-on--click'           => 'actions.openModal',
					'data-wp-bind--aria-expanded' => 'state.modalExpanded',
				),
				$props['trigger'] ?? ''
			),
			Html::element(
				'div',
				$backdrop_attrs,
				Html::element(
					'div',
					array(
						'class'    => 'sp-modal-dialog',
						'tabindex' => '-1',
					),
					Html::element( 'div', array( 'class' => 'sp-modal-header' ), ...$header_children ),
					Html::element( 'div', array( 'class' => 'sp-modal-body' ), $props['children'] ?? null )
				)
			)
		);
	}

	/**
	 * `<CopyButton text="..." label? copiedLabel? timeout? id? className? />`.
	 *
	 * @param array<string, mixed> $props
	 */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the compiled PHP method name.
	public static function copyButton( array $props ): Html {
		self::mark_used();
		$base_id      = self::next_id( 'copy', self::opt_str( $props['id'] ?? null ) );
		$text         = self::str_prop( $props['text'] ?? null, '' );
		$label        = self::str_prop( $props['label'] ?? null, 'Copy' );
		$copied_label = self::str_prop( $props['copiedLabel'] ?? null, 'Copied' );
		$timeout      = isset( $props['timeout'] ) && is_numeric( $props['timeout'] ) ? max( 100, (int) $props['timeout'] ) : 2000;

		$inner = isset( $props['children'] ) && JsUndefined::Value !== $props['children'] && null !== $props['children']
			? $props['children']
			: Html::element(
				'span',
				array(
					'class'        => 'sp-copy-button-label',
					'data-wp-text' => 'state.copyLabel',
				),
				$label
			);

		return Html::element(
			'button',
			array(
				'id'                       => $base_id,
				'type'                     => 'button',
				'class'                    => self::join_classes( 'sp-copy-button', self::opt_str( $props['className'] ?? null ) ),
				'aria-label'               => $label,
				'data-wp-interactive'      => self::NAMESPACE,
				'data-wp-context'          => self::context_json(
					array(
						'text'        => $text,
						'label'       => $label,
						'copiedLabel' => $copied_label,
						'timeout'     => $timeout,
						'copied'      => false,
					)
				),
				'data-wp-on--click'        => 'actions.copy',
				'data-wp-class--is-copied' => 'context.copied',
				'data-wp-bind--aria-label' => 'state.copyLabel',
			),
			$inner
		);
	}

	/**
	 * `<ThemeToggle defaultTheme? storageKey? lightLabel? darkLabel? label? id? className? />`.
	 *
	 * @param array<string, mixed> $props
	 */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the compiled PHP method name.
	public static function themeToggle( array $props ): Html {
		self::mark_used();
		$base_id       = self::next_id( 'theme', self::opt_str( $props['id'] ?? null ) );
		$default_theme = self::str_prop( $props['defaultTheme'] ?? null, 'system' );
		if ( ! in_array( $default_theme, array( 'light', 'dark', 'system' ), true ) ) {
			$default_theme = 'system';
		}
		$initial     = 'dark' === $default_theme ? 'dark' : 'light';
		$storage_key = self::str_prop( $props['storageKey'] ?? null, 'sp-theme' );
		$light_label = self::str_prop( $props['lightLabel'] ?? null, 'Light' );
		$dark_label  = self::str_prop( $props['darkLabel'] ?? null, 'Dark' );
		$aria_label  = self::str_prop( $props['label'] ?? null, 'Toggle theme' );

		return Html::element(
			'button',
			array(
				'id'                         => $base_id,
				'type'                       => 'button',
				'class'                      => self::join_classes( 'sp-theme-toggle', self::opt_str( $props['className'] ?? null ) ),
				'aria-label'                 => $aria_label,
				'aria-pressed'               => 'dark' === $initial ? 'true' : 'false',
				'data-theme'                 => $initial,
				'data-wp-interactive'        => self::NAMESPACE,
				'data-wp-context'            => self::context_json(
					array(
						'theme'        => $initial,
						'defaultTheme' => $default_theme,
						'storageKey'   => $storage_key,
						'lightLabel'   => $light_label,
						'darkLabel'    => $dark_label,
					)
				),
				'data-wp-init'               => 'callbacks.initTheme',
				'data-wp-on--click'          => 'actions.toggleTheme',
				'data-wp-bind--aria-pressed' => 'state.isDarkAttr',
				'data-wp-bind--data-theme'   => 'context.theme',
			),
			Html::element(
				'span',
				array(
					'class'        => 'sp-theme-toggle-label',
					'data-wp-text' => 'state.themeLabel',
				),
				'dark' === $initial ? $dark_label : $light_label
			)
		);
	}
}
