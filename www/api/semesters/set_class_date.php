<?php
declare(strict_types=1);
// POST /api/semesters/set_class_date.php — Add or change one class date at a location.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $id = SemesterManagement::saveClassDate(
        $ctx, $p['semester_id'], $p['location_id'], $p['date'],
        ($p['is_active'] ?? true) ? 'active' : 'inactive',
        array_key_exists('title', $p) ? $p['title'] : null,
        $p['start_time'] ?? null, $p['end_time'] ?? null
    );
    return ['class_date' => ApiSerialize::classDate(SemesterManagement::findLocationDate($id))];
});
