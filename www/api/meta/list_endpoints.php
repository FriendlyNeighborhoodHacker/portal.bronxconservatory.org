<?php
declare(strict_types=1);
// GET /api/meta/list_endpoints.php — Every endpoint this token may call, with its method, scope and parameters.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $scopes = (string)Api::currentToken()['scopes'];
    $area = $p['area'] ?? '';
    $out = [];
    foreach (Api::registry() as $key => $entry) {
        if ($area !== '' && !str_starts_with($key, $area . '/')) continue;
        if (!Api::mayCall($entry, Api::currentUser(), $scopes)) continue;
        $out[] = ['endpoint' => $key, 'path' => '/api/' . $key . '.php'] + $entry;
    }
    return ['endpoints' => $out];
});
