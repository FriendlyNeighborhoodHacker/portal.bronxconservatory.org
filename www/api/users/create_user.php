<?php
declare(strict_types=1);
// POST /api/users/create_user.php — Add a person who is not (yet) a student, teacher or parent: staff, usually.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    if ($p['mode'] === 'require_password_setup') {
        Api::requireScope('email:send', 'Creating someone in "require_password_setup" mode sends them an email.');
    }
    if (!empty($p['is_admin'])) {
        Api::requireScope('users:admin', 'Making someone an admin needs more than people:write.');
    }
    $id = UserManagement::createUser($ctx, [
        'first_name' => $p['first_name'], 'last_name' => $p['last_name'], 'email' => $p['email'] ?? '',
        'is_admin' => !empty($p['is_admin']),
        'no_login' => $p['mode'] === 'no_login',
        'require_password_setup' => $p['mode'] === 'require_password_setup',
    ]);
    $user = UserManagement::findById($id);
    return ['user' => ApiSerialize::user($user), 'invite_sent_to' => $p['mode'] === 'require_password_setup' ? (string)$user['email'] : null];
});
