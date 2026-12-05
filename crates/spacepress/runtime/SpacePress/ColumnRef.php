<?php

declare(strict_types=1);

namespace SpacePress;

/** One column of a Source (§3.2). */
final class ColumnRef {

	public function __construct(
		/** SQL expression yielding the STORAGE-form value; '{a}' = base alias, '{j}' = this column's join alias. */
		public readonly string $expr,
		/** Join emitted once per (query alias, column) when the column is used; '' when none. */
		public readonly string $join,
		/** Comparison expression for typed operators; '' = use expr. */
		public readonly string $cmpExpr, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.
		/** 'scalar' | 'serialized-list' | 'json' — decides which operators Sql allows (§3.5). */
		public readonly string $kind,
		/** Optional shared join key (e.g. 'meta'): columns with the same key share one JOIN and alias. */
		public readonly string $join_key = '',
	) {
	}

	/** The §3.5 kind for a schema column type. */
	public static function kindFor( string $type ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.
		return match ( $type ) {
			'json', 'group', 'repeater', 'blocks' => 'json',
			'mediaList', 'select' => 'serialized-list',
			default => 'scalar',
		};
	}
}
