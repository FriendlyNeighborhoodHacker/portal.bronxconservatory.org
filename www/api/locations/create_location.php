<?php
declare(strict_types=1);
// POST /api/locations/create_location.php — Add a location.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $id = LocationManagement::create($ctx, $p['name'], ($p['address'] ?? '') !== '' ? $p['address'] : null, !empty($p['is_online']));
    return ['location' => ApiSerialize::location(LocationManagement::find($id))];
});
