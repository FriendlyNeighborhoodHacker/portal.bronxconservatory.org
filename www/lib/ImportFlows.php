<?php
declare(strict_types=1);

foreach (['CsvImport', 'TeacherCsvImport', 'PeopleCsvImport', 'LocationCsvImport', 'LocationDatesCsvImport', 'LocationWeekdaysCsvImport',
          'LocationTeachersCsvImport', 'HoldBlocksCsvImport', 'SemesterReservationsCsvImport', 'LedgerEntriesCsvImport', 'SemesterManagement'] as $__class) {
    require_once __DIR__ . '/' . $__class . '.php';
}
unset($__class);

/**
 * The CSV imports the portal has, in the order a semester is set up: each
 * one's key (the ?flow= of the import pages and the `type` of the API), its
 * title, the *CsvImport class that validates and commits it, and whether it
 * needs a semester. The import pages (www/admin/import/) and the API
 * (www/api/imports/) both read this list.
 */
class ImportFlows {
    public static function all(): array {
        return [
            'locations' => ['title' => 'Import Locations', 'class' => 'LocationCsvImport', 'needs_semester' => false, 'default_next' => '/admin/locations.php'],
            'teachers' => ['title' => 'Import Teachers', 'class' => 'TeacherCsvImport', 'needs_semester' => false, 'default_next' => '/admin/teachers.php'],
            'people' => ['title' => 'Import Students & Parents', 'class' => 'PeopleCsvImport', 'needs_semester' => false, 'default_next' => '/admin/students.php'],
            'location_weekdays' => ['title' => 'Import Class Days', 'class' => 'LocationWeekdaysCsvImport', 'needs_semester' => true, 'default_next' => '/admin/semesters.php'],
            'location_dates' => ['title' => 'Import Location Dates', 'class' => 'LocationDatesCsvImport', 'needs_semester' => true, 'default_next' => '/admin/semesters.php'],
            'location_teachers' => ['title' => 'Import Location Teachers', 'class' => 'LocationTeachersCsvImport', 'needs_semester' => true, 'default_next' => '/admin/semesters.php'],
            'hold_blocks' => ['title' => 'Import Hold Blocks', 'class' => 'HoldBlocksCsvImport', 'needs_semester' => true, 'default_next' => '/admin/semesters.php'],
            'reservations' => ['title' => 'Import Schedule', 'class' => 'SemesterReservationsCsvImport', 'needs_semester' => true, 'default_next' => '/admin/semesters.php'],
            'ledger_entries' => ['title' => 'Import Charges & Payments', 'class' => 'LedgerEntriesCsvImport', 'needs_semester' => true, 'default_next' => '/admin/semesters.php'],
        ];
    }

    /**
     * Parse CSV text and validate it for one import, without writing. Columns
     * are matched to the import's fields by header; $mapping ([header =>
     * field]) overrides. Returns ['headers', 'mapping' (one field or '' per
     * column), 'context', 'class', 'rows' => the import's validated rows
     * (row, data, status, changes, messages)]. $semesterId is required by
     * the imports that need one.
     */
    public static function validate(string $type, string $csv, ?int $semesterId, array $mapping = [], string $delimiter = ','): array {
        $flow = self::all()[$type] ?? null;
        if ($flow === null) {
            throw new InvalidArgumentException('Unknown import type "' . $type . '". Types: ' . implode(', ', array_keys(self::all())) . '.');
        }
        if ($flow['needs_semester'] && (!$semesterId || !SemesterManagement::find($semesterId))) {
            throw new InvalidArgumentException('This import needs a semester.');
        }
        $class = $flow['class'];
        $parsed = CsvImport::parseCsv($csv, $delimiter);
        if (!$parsed['headers'] || !$parsed['rows']) {
            throw new InvalidArgumentException('The CSV needs a header row and at least one data row.');
        }
        $fields = $class::targetFields();
        $columns = CsvImport::suggestColumnMapping($parsed['headers'], $fields);
        foreach ($mapping as $header => $field) {
            $i = array_search((string)$header, $parsed['headers'], true);
            if ($i === false) {
                throw new InvalidArgumentException('The mapping names a column the CSV does not have: "' . $header . '".');
            }
            if ($field !== '' && !isset($fields[$field])) {
                throw new InvalidArgumentException('The mapping names an unknown field "' . $field . '". Fields: ' . implode(', ', array_keys($fields)) . '.');
            }
            foreach ($columns as $k => $existing) {
                if ($field !== '' && $existing === $field) {
                    $columns[$k] = '';   // a field is fed by one column
                }
            }
            $columns[$i] = (string)$field;
        }
        $context = $flow['needs_semester'] ? ['semester_id' => (int)$semesterId] : [];
        return ['headers' => $parsed['headers'], 'mapping' => $columns, 'context' => $context, 'class' => $class,
                'rows' => $class::validateRows(CsvImport::applyMapping($parsed['rows'], $columns), $context)];
    }
}
