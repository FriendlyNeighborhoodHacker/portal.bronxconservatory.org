<?php
declare(strict_types=1);
// POST /api/settings/update_settings.php — Change settings; only the ones sent are changed.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $values = Api::only($p, array_keys(Settings::ADMIN_SETTINGS));
    if (!$values) {
        throw new ApiException('bad_request', 'Nothing to change was sent.');
    }
    $saved = Settings::updateFromAdmin($ctx, $values);
    $out = [];
    foreach ($saved as $key) {
        $out[$key] = Settings::get($key, '');
    }
    return ['saved' => $out];
});
