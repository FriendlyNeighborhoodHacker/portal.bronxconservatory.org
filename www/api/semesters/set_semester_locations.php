<?php
declare(strict_types=1);
// POST /api/semesters/set_semester_locations.php — Replace the list of locations in use in a semester.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    foreach ($p['location_ids'] as $locationId) {
        ApiViews::need(LocationManagement::find($locationId), 'Location ' . $locationId);
    }
    SemesterManagement::setActiveLocations($ctx, $p['semester_id'], $p['location_ids']);
    return ['semester' => ApiViews::semesterDetail(SemesterManagement::find($p['semester_id']), true)];
});
