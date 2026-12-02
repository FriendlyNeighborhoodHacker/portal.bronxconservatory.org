<?php
declare(strict_types=1);
// POST /api/semesters/create_semester.php — Create a semester with its dates and fees (cents).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $id = SemesterManagement::createSemester(
        $ctx, $p['season'], $p['year'], $p['start_date'], $p['end_date'],
        ApiViews::semesterPricing($p), $p['second_installment_due_date'] ?? null
    );
    return ['semester' => ApiViews::semesterDetail(SemesterManagement::find($id), true)];
});
