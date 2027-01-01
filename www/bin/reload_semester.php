#!/usr/bin/env php
<?php
// Reload ONE semester's student data from a real-data directory, leaving every
// other semester and every person alone.
//
//   1. Clear the semester's student data: lesson reservations (and their
//      lessons), hold blocks, ledger entries, parent credits and
//      registrations (leads). The semester itself, its pricing, locations,
//      class days, class dates and teacher columns are KEPT.
//   2. Apply the directory with RealDataLoader::load(..., reset: false): new
//      people are added (existing ones are matched, not duplicated), then the
//      semester's files are imported on top.
//
// Without --commit it only reports what step 1 would delete. No email is sent
// by either step. Back up the database first.
//
// Usage:
//   php reload_semester.php --season=spring --year=2027 --dir=/path/to/real_data_dir \
//       --admin-email=someone@example.org [--commit]
declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../lib/RealDataLoader.php';
require_once __DIR__ . '/../lib/ActivityLog.php';

$opts = getopt('', ['season:', 'year:', 'dir:', 'admin-email:', 'commit']);
$season = strtolower((string)($opts['season'] ?? ''));
$year = (int)($opts['year'] ?? 0);
$dir = rtrim((string)($opts['dir'] ?? ''), '/');
$adminEmail = strtolower(trim((string)($opts['admin-email'] ?? '')));
$commit = array_key_exists('commit', $opts);
if ($season === '' || $year <= 0 || $dir === '' || $adminEmail === '') {
    fwrite(STDERR, "Usage: php reload_semester.php --season=spring --year=2027 --dir=DIR --admin-email=EMAIL [--commit]\n");
    exit(2);
}

try {
    date_default_timezone_set(Settings::timezone());
} catch (\Throwable $e) {
    // Settings unreachable: keep the server default.
}

$pdo = pdo();
$semester = SampleDataLoader::findSemester($season, $year);
if (!$semester) {
    fwrite(STDERR, "No $season $year semester.\n");
    exit(1);
}
$semesterId = (int)$semester['id'];

$admin = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = ? AND is_admin = 1 AND is_deleted = 0');
$admin->execute([$adminEmail]);
$adminId = (int)$admin->fetchColumn();
if ($adminId <= 0) {
    fwrite(STDERR, "No active admin with email $adminEmail.\n");
    exit(1);
}
$ctx = new UserContext($adminId, true);

// The semester's directory must be the one in semesters.json, and that file
// must describe this semester only — a reload must never touch another term.
$manifest = json_decode((string)@file_get_contents($dir . '/semesters.json'), true);
$specs = (array)($manifest['semesters'] ?? []);
if (count($specs) !== 1 || strtolower((string)$specs[0]['season']) !== $season || (int)$specs[0]['year'] !== $year) {
    fwrite(STDERR, "semesters.json in $dir must describe exactly $season $year.\n");
    exit(1);
}

// Child rows first; lessons cascade to their notes and resources, leads to
// their students and notes.
$clear = [
    'leads (registrations)' => 'DELETE FROM leads WHERE semester_id = ?',
    'parent credits' => 'DELETE FROM parent_credit_entries WHERE semester_id = ?',
    'ledger entries' => 'DELETE FROM ledger_entries WHERE semester_id = ?',
    'lessons' => 'DELETE FROM lessons WHERE semester_id = ?',
    'hold blocks' => 'DELETE FROM semester_hold_blocks WHERE semester_id = ?',
    'hold block reservations' => 'DELETE FROM semester_hold_block_reservations WHERE semester_id = ?',
    'lesson reservations' => 'DELETE FROM semester_lesson_reservations WHERE semester_id = ?',
];

$label = ucfirst($season) . " $year (semester $semesterId)";
echo ($commit ? 'Reloading ' : 'DRY RUN — would reload ') . "$label from $dir\n";
foreach ($clear as $what => $sql) {
    $count = $pdo->prepare(preg_replace('/^DELETE FROM/', 'SELECT COUNT(*) FROM', $sql));
    $count->execute([$semesterId]);
    echo sprintf("  %-26s %5d to delete\n", $what, (int)$count->fetchColumn());
}
if (!$commit) {
    echo "Nothing changed. Add --commit to clear and load.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    foreach ($clear as $sql) {
        $pdo->prepare($sql)->execute([$semesterId]);
    }
    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Clear failed, nothing deleted: ' . $e->getMessage() . "\n");
    exit(1);
}
ActivityLog::log($ctx, 'semester.student_data_cleared', ['semester_id' => $semesterId, 'source' => 'reload_semester.php']);
echo "Cleared.\n";

try {
    $result = RealDataLoader::load($ctx, $dir, false);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Load stopped: ' . $e->getMessage() . "\n(The clear has happened; fix the file and run again — the clear is repeatable.)\n");
    exit(1);
}
foreach ($result['steps'] as $step) {
    echo sprintf("  %-55s created %4d  updated %4d  skipped %4d\n",
        $step['label'], $step['created'] ?? 0, $step['updated'] ?? 0, $step['skipped'] ?? 0);
}
echo "Done.\n";
