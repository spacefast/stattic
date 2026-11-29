<?php
declare(strict_types=1);

require_once __DIR__ . '/../../shared/context.php';

// Response tables compiled before the /__zero cutover carry only the legacy
// spellings, and a version is immutable: the serve ladder folds a canonical
// control path to its legacy twin when the table has no canonical row.
function _stattic_zero_legacy_control_path(string $path): ?string
{
    $normalized = '/' . trim(strtolower($path), '/');
    if ($normalized === STATTIC_ZERO_CANONICAL_NAMESPACE_PATH . '/auth/start') {
        return STATTIC_RUNTIME_NAMESPACE_PATH . '/zero/auth/gravatar/start';
    }
    if (str_starts_with($normalized, STATTIC_ZERO_CANONICAL_NAMESPACE_PATH . '/')) {
        return STATTIC_RUNTIME_NAMESPACE_PATH . '/zero'
            . substr($normalized, strlen(STATTIC_ZERO_CANONICAL_NAMESPACE_PATH));
    }
    return null;
}
