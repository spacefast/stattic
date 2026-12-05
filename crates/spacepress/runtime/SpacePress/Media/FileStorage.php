<?php

declare(strict_types=1);

namespace SpacePress\Media;

/**
 * Private-file metadata and byte persistence. Files owns the rules; WordPress stores rows
 * in `{prefix}sp__files` and bytes in the app's configured upload backend.
 */
interface FileStorage {

	public function secret(): string;

	/** Null when uploads are safe; otherwise why not (answered as 503 files_unavailable). */
	public function unavailable(): ?string;

	/** Persist $tmpPath under private identity $rel (removed again if the transaction rolls back). */
	public function store( string $tmpPath, string $rel ): void; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the existing PHP variable name.

	/** @param array{bucket: string, filename: string, mime: string, size: int, path: string, ownerId: ?int, createdAt: string} $row */
	public function insert( array $row ): int;

	/**
	 * @param list<int> $ids
	 * @return array<int, array{id: int, bucket: string, filename: string, mime: string, size: int, path: string, ownerId: ?int, createdAt: string}>
	 */
	public function getMany( array $ids, bool $including_retired = false ): array; // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.

	/** Retain the immutable bytes and metadata for revision restores. */
	public function set_retired( int $id, bool $retired ): void;

	public function intact( array $row ): bool;

	/** Prepare a bounded download; provider failures must occur before response headers. */
	public function stream( string $rel ): \Closure;

	/** Absolute or root-relative URL of an API route ('/files/decks/1/download'). */
	public function apiUrl( string $route ): string; // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing PHP method name.

	/** `GET /_schema` `runtime.privateFiles`. */
	public function describe(): array;
}
