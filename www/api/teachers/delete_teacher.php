<?php
declare(strict_types=1);
// POST /api/teachers/delete_teacher.php — Delete a teacher: hidden and unable to sign in, history kept, undone by restore_user.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needTeacher($p['id']);
    UserManagement::deleteUser($ctx, $p['id']);
    return ['deleted' => true, 'id' => $p['id'],
            // Their columns, reservations and lessons still stand until someone moves or deletes them.
            'reservations_still_on_the_schedule' => ApiSerialize::list(ReservationManagement::reservationsForTeacher($p['id']), [ApiSerialize::class, 'reservation'])];
});
