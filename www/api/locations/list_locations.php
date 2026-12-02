<?php
declare(strict_types=1);
// GET /api/locations/list_locations.php — Every location with its address; is_online marks one taught by video.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['locations' => ApiSerialize::list(LocationManagement::all(!empty($p['active_only'])), [ApiSerialize::class, 'location'])];
});
