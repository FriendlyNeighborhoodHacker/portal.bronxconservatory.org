<?php
declare(strict_types=1);
// POST /api/users/update_user.php — Change a person's name, email or contact details.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needUser($p['id']);
    $fields = Api::only($p, ApiViews::PERSON_FIELDS);
    if (!$fields) {
        throw new ApiException('bad_request', 'Nothing to change was sent.');
    }
    UserManagement::updateProfile($ctx, $p['id'], $fields);
    return ['user' => ApiSerialize::user(UserManagement::findById($p['id']))];
});
