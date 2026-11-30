<?php
declare(strict_types=1);

// The Zero v2 half of the box job worker (shared/spacepress-worker.php), loaded
// only for a Space whose live production version is Zero v2.

require_once __DIR__ . '/../../shared/spacepress-worker.php';
require_once __DIR__ . '/zero-v2.php';

/** The worker target for a Zero v2 production version, once it is ready. */
function _stattic_zero_v2_worker_target(string $versionRoot, string $spaceId, string $environment, string $versionId): array
{
    if (!is_file($versionRoot . '/.zero-compiled/ready.json')) throw new RuntimeException('Zero worker live version is not ready.');
    return [
        'space_id' => $spaceId,
        'environment' => $environment,
        'version_id' => $versionId,
        'runtime' => 'zero_v2',
        'legacy_prefix' => true,
        'legacy_typedpress' => false,
    ];
}

/** WP-CLI bootstrap for a worker tick on a Zero v2 version, which runs from cron in the CLI namespace. */
function _stattic_zero_v2_wp_bootstrap(string $privateRoot, string $spaceId, string $versionId): string
{
    $authority = ['zero_generation' => 'v2', 'users' => ['enabled' => _stattic_zero_v2_users_enabled($privateRoot, $spaceId)]];
    return 'require_once ' . var_export(__DIR__ . '/../../shared/context.php', true) . ';'
        . 'require_once ' . var_export(__DIR__ . '/../../shared/storage.php', true) . ';'
        . 'require_once ' . var_export(__DIR__ . '/zero-v2.php', true) . ';'
        . '_stattic_zero_v2_select(' . var_export($privateRoot, true) . ',' . var_export($spaceId, true) . ',' . var_export($versionId, true) . ',' . var_export($authority, true) . ', false);';
}
