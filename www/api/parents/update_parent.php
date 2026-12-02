<?php
declare(strict_types=1);
// POST /api/parents/update_parent.php — Change a parent's details.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needUser($p['id'], 'Parent');
    if (!$ctx->admin && $ctx->id !== $p['id']) {
        throw new ForbiddenException('A parent\'s details are for admins and that parent to change.');
    }
    $fields = Api::only($p, ApiViews::PERSON_FIELDS);
    if (!$fields) {
        throw new ApiException('bad_request', 'Nothing to change was sent.');
    }
    UserManagement::updateProfile($ctx, $p['id'], $fields);
    return ['parent' => ApiSerialize::user(UserManagement::findById($p['id']))];
});
