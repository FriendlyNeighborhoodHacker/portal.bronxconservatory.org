<?php
declare(strict_types=1);
// POST /api/locations/update_location.php — Change a location's name or address, mark it online, or retire it (is_active=0).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $current = ApiViews::need(LocationManagement::find($p['id']), 'Location');
    LocationManagement::update(
        $ctx, $p['id'],
        ($p['name'] ?? '') !== '' ? $p['name'] : (string)$current['name'],
        array_key_exists('address', $p) ? ($p['address'] !== '' ? $p['address'] : null) : ($current['address'] ?? null),
        $p['is_active'] ?? (bool)$current['is_active'],
        $p['is_online'] ?? null
    );
    return ['location' => ApiSerialize::location(LocationManagement::find($p['id']))];
});
