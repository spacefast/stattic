<?php
declare(strict_types=1);

// Isolated runtime compatibility hooks for older control-plane images,
// pre-migration overlays, and legacy identifiers.
//
// Retirement milestones: S13 / legacy `anon_` guest ids. Tracked in
// `apps/control-plane/src/compat/old-engine.ts` and
// `GET /superadmin/product-analytics/share-retirement`.

// Legacy guest pseudonym format (`anon_` + 32 hex) issued before `pg1_`
// base64url guest ids. Kept so a guest who commented before this engine stays
// the same guest; new ids are always `pg1_`.
function _stattic_is_legacy_anonymous_id(mixed $value): bool
{
    return is_string($value) && preg_match('/\Aanon_[a-f0-9]{32}\z/', $value) === 1;
}

// old-engine-compat: S13 older Space runtime credentials. An older control
// plane reads only this; a newer one checks the Space token first and refuses
// this once it has registered the box's key.
function _stattic_access_legacy_exchange_header(array $exchange): string
{
    return 'Spacefast-Runtime-Exchange: ' . $exchange['credential'];
}
