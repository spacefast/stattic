<?php

declare(strict_types=1);

namespace SpacePress\Render;

use SpacePress\Html;
use SpacePress\JsArray;

final class FileList {

	public static function render( mixed $paths ): Html {
		$paths = $paths instanceof JsArray ? $paths->a : $paths;
		static $row_template, $list_template;
		$row_template  ??= rtrim( (string) file_get_contents( __DIR__ . '/FileListRow.html' ) );
		$list_template ??= rtrim( (string) file_get_contents( __DIR__ . '/FileList.html' ) );
		$rows            = '';
		foreach ( is_array( $paths ) ? $paths : array() as $path ) {
			if ( ! is_string( $path ) || ! str_starts_with( $path, '/' ) || str_contains( $path, '\\' ) || preg_match( '/[\x00-\x1f\x7f]/', $path ) ) {
				continue;
			}
			$segments = explode( '/', substr( $path, 1 ) );
			if ( array_intersect( $segments, array( '', '.', '..' ) ) !== array() ) {
				continue;
			}
			$rows .= strtr(
				$row_template,
				array(
					'{{href}}'  => '/' . implode( '/', array_map( 'rawurlencode', $segments ) ),
					'{{label}}' => Html::escape( $segments[ count( $segments ) - 1 ] ),
				)
			);
		}
		return Html::raw( str_replace( '{{rows}}', $rows, $list_template ) );
	}
}
