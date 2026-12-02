<?php
declare(strict_types=1);
// POST /api/semesters/update_semester.php — Change a semester's season, year, dates or fees.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $current = ApiViews::need(SemesterManagement::find($p['id']), 'Semester');
    SemesterManagement::updateSemester(
        $ctx, $p['id'],
        ($p['season'] ?? '') !== '' ? $p['season'] : (string)$current['season'],
        $p['year'] ?? (int)$current['year'],
        $p['start_date'] ?? (string)$current['start_date'],
        $p['end_date'] ?? (string)$current['end_date'],
        ApiViews::semesterPricing($p, $current),
        array_key_exists('second_installment_due_date', $p) ? $p['second_installment_due_date'] : ($current['second_installment_due_date'] ?? null)
    );
    $semester = SemesterManagement::find($p['id']);
    return [
        'semester' => ApiViews::semesterDetail($semester, true),
        // Worth knowing after a date change: the class calendar is not moved with it.
        'class_dates_outside_the_semester' => SemesterManagement::countLocationDatesOutsideRange($p['id'], (string)$semester['start_date'], (string)$semester['end_date']),
    ];
});
