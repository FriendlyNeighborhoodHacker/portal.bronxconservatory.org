<?php
declare(strict_types=1);
// GET /api/locations/get_location.php — One location.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['location' => ApiSerialize::location(ApiViews::need(LocationManagement::find($p['id']), 'Location'))];
});
