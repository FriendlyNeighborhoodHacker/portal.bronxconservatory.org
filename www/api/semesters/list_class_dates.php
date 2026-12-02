<?php
declare(strict_types=1);
// GET /api/semesters/list_class_dates.php — A semester's class calendar: every date each location holds classes, and the breaks (is_active false, titled e.g.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['semester_id' => $p['semester_id'],
            'class_dates' => ApiSerialize::list(SemesterManagement::locationDates($p['semester_id'], $p['location_id'] ?? null), [ApiSerialize::class, 'classDate'])];
});
