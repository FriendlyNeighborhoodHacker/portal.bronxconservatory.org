<?php
declare(strict_types=1);
// POST /api/students/delete_student.php — Delete a student: they vanish from lists and cannot sign in, but every lesson, note and ledger line stays, and restore_user undoes it.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needStudent($p['id']);
    UserManagement::deleteUser($ctx, $p['id']);
    return ['deleted' => true, 'id' => $p['id'],
            // Their slots still stand on the schedule until someone deletes them.
            'reservations_still_on_the_schedule' => ApiSerialize::list(ReservationManagement::reservationsForStudent($p['id']), [ApiSerialize::class, 'reservation'])];
});
