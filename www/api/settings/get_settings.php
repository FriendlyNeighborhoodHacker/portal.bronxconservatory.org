<?php
declare(strict_types=1);
// GET /api/settings/get_settings.php — The portal's settings: site title, home-page announcement, time zone, site URL, contact phone, the semester public registration is open for (empty:...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $out = [];
    foreach (Settings::ADMIN_SETTINGS as $key => $definition) {
        if ($definition['type'] === 'file') continue;
        $value = Settings::get($key, '');
        $decoded = $definition['type'] === 'lines' ? json_decode($value, true) : null;
        $out[$key] = ['value' => $definition['type'] === 'lines' ? (is_array($decoded) ? $decoded : []) : $value,
                      'label' => $definition['label'], 'hint' => $definition['hint']];
    }
    return ['settings' => $out];
});
