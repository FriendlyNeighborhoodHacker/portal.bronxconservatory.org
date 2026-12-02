<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/Application.php';
require_once __DIR__ . '/CsvImport.php';
require_once __DIR__ . '/LocationManagement.php';
require_once __DIR__ . '/LocationCsvImport.php';
require_once __DIR__ . '/TeacherCsvImport.php';
require_once __DIR__ . '/PeopleCsvImport.php';
require_once __DIR__ . '/LocationWeekdaysCsvImport.php';
require_once __DIR__ . '/LocationDatesCsvImport.php';
require_once __DIR__ . '/LocationTeachersCsvImport.php';
require_once __DIR__ . '/HoldBlocksCsvImport.php';
require_once __DIR__ . '/SemesterReservationsCsvImport.php';
require_once __DIR__ . '/LedgerEntriesCsvImport.php';
require_once __DIR__ . '/SemesterManagement.php';
require_once __DIR__ . '/ReservationManagement.php';
require_once __DIR__ . '/LeadManagement.php';
require_once __DIR__ . '/InquiryManagement.php';
require_once __DIR__ . '/../settings.php';

/**
 * One-click load of sample_data/ on a dev instance: clears everything a
 * previous load (or a demo) put in the database, then walks every file
 * through the real importers in the order sample_data/README.md prescribes
 * (general/ once, then Fall 2026's files and its leads, then Spring 2027's
 * files and the pre-populate from fall). This is exactly what an admin would
 * do by hand through the setup wizard; nothing here bypasses validation.
 *
 * Re-running is safe because it starts with the reset: the result is the
 * same fresh demo every time. The reset mirrors reset_db.sh — semesters and
 * everything hanging off them, the ledger, leads and uncompleted forms, and
 * every person except developer accounts and the admin running the load.
 * Settings, announcements, email templates and the logs are kept.
 *
 * The directory is found through SAMPLE_DATA_DIR in config.local.php, falling
 * back to the repository layout (sample_data/ beside www/). On a deployed
 * server www/ is copied out of the checkout, so the constant is how the
 * loader finds the checkout's copy.
 */
class SampleDataLoader {

    public const FALL = ['season' => 'fall', 'year' => 2026, 'start' => '2026-09-08', 'end' => '2026-12-20', 'dir' => 'fall_semester'];
    public const SPRING = ['season' => 'spring', 'year' => 2027, 'start' => '2027-01-25', 'end' => '2027-05-23', 'dir' => 'spring_semester'];

    /** The two locations general/locations.csv creates; both semesters use both. */
    private const LOCATION_NAMES = ['Access Bronx Charter School', 'Bronx Community College'];

    /** Matches the amounts fall_semester/ledger_entries.csv charges. */
    private const PRICING = [
        'registration_fee' => '35',
        'lesson_fee_30_minutes' => '420',
        'lesson_fee_60_minutes' => '840',
        'guitar_ensemble_fee' => '150',
        'lesson_fee_30_minutes_nonresident' => '470',
        'lesson_fee_60_minutes_nonresident' => '940',
        'guitar_ensemble_fee_nonresident' => '175',
        'recital_fee' => '15',
        'installment_plan_fee' => '20',
        'lessons_per_semester' => 15,
    ];

    /** Absolute path to the sample_data directory, or '' when none is found. */
    public static function sampleDataDir(): string {
        $dir = defined('SAMPLE_DATA_DIR') && SAMPLE_DATA_DIR !== ''
            ? (string)SAMPLE_DATA_DIR
            : dirname(__DIR__, 2) . '/sample_data';
        return is_dir($dir) ? $dir : '';
    }

    /** Both conditions for offering the loader: DEV_SITE is on and there is a directory to load from. */
    public static function isAvailable(): bool {
        return Application::isDevSite() && self::sampleDataDir() !== '';
    }

    /**
     * Load everything. Returns one summary line per step, in order:
     * [['label' => 'general/locations.csv', 'created' => n, 'updated' => n, 'skipped' => n], ...]
     * plus ['fall_semester_id' => id, 'spring_semester_id' => id] under 'semesters'.
     *
     * Throws on the first file with an invalid row (the message names the file,
     * row and problem); steps already committed stay committed, as they would
     * if an admin had stopped part-way through the wizard.
     */
    public static function load(?UserContext $ctx): array {
        if (!$ctx || !$ctx->admin) {
            throw new ForbiddenException('Admins only');
        }
        $root = self::sampleDataDir();
        if ($root === '') {
            throw new RuntimeException('Sample data directory not found. Set SAMPLE_DATA_DIR in config.local.php.');
        }

        $steps = [];
        $steps[] = self::reset($ctx);
        $steps[] = self::importFile($ctx, $root, 'general/locations.csv', LocationCsvImport::class);
        $steps[] = self::importFile($ctx, $root, 'general/teachers.csv', TeacherCsvImport::class);
        $steps[] = self::importFile($ctx, $root, 'general/people.csv', PeopleCsvImport::class);

        $locationIds = self::sampleLocationIds();

        [$fallId, $fallStep] = self::ensureSemester($ctx, self::FALL, $locationIds);
        $steps[] = $fallStep;
        foreach (self::importSemesterFiles($ctx, $root, $fallId, self::FALL['dir']) as $step) {
            $steps[] = $step;
        }
        // Registration is open for fall, so the leads' quotes and the public
        // /register/ flow both price against it.
        Settings::set('registration_semester_id', (string)$fallId);
        $steps[] = self::importLeads($ctx, $root, $fallId, self::FALL['dir'] . '/leads.json');

        [$springId, $springStep] = self::ensureSemester($ctx, self::SPRING, $locationIds);
        $steps[] = $springStep;
        foreach (self::importSemesterFiles($ctx, $root, $springId, self::SPRING['dir']) as $step) {
            $steps[] = $step;
        }

        $carried = ReservationManagement::carryForwardFromSemester($ctx, $springId, $fallId);
        $steps[] = [
            'label' => 'Pre-populate Spring 2027 from Fall 2026',
            'created' => (int)$carried['created'],
            'updated' => 0,
            'skipped' => (int)$carried['skipped'],
        ];

        ActivityLog::log($ctx, 'sample_data.loaded', [
            'fall_semester_id' => $fallId,
            'spring_semester_id' => $springId,
            'steps' => count($steps),
        ]);

        return [
            'steps' => $steps,
            'semesters' => ['fall_semester_id' => $fallId, 'spring_semester_id' => $springId],
        ];
    }

    /** Human-readable one-liner for a flash message. */
    public static function summarize(array $result): string {
        $parts = [];
        foreach ($result['steps'] as $step) {
            $bits = [];
            if (!empty($step['deleted'])) $bits[] = $step['deleted'] . ' deleted';
            if ($step['created']) $bits[] = $step['created'] . ' created';
            if ($step['updated']) $bits[] = $step['updated'] . ' updated';
            if ($step['skipped']) $bits[] = $step['skipped'] . ' skipped';
            $parts[] = $step['label'] . ': ' . ($bits ? implode(', ', $bits) : 'nothing to do');
        }
        return 'Sample data loaded. ' . implode('; ', $parts) . '.';
    }

    // ── Steps ─────────────────────────────────────────────────────────────

    /**
     * Wipe what a load creates so the next load starts clean: the same
     * tables as reset_db.sh, plus leads and uncompleted forms. Kept: settings,
     * announcements, email templates, instruments, locations (the locations
     * import updates them in place), both logs, and the people who must
     * survive — developer accounts and the admin doing the reset. Returns a
     * step summary whose 'deleted' is the number of user rows removed.
     *
     * $keepEmails names further accounts to leave exactly as they are (row,
     * password and flags untouched) — RealDataLoader passes the staff admins.
     */
    public static function reset(?UserContext $ctx, array $keepEmails = []): array {
        if (!$ctx || !$ctx->admin) {
            throw new ForbiddenException('Admins only');
        }
        $pdo = pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ([
                // Semester machinery (children first; cascades do not fire with FK checks off).
                'lesson_resources', 'lesson_notes', 'lessons',
                'semester_lesson_reservations', 'semester_hold_blocks', 'semester_hold_block_reservations',
                'semester_location_teachers', 'semester_location_dates', 'semester_location_weekdays',
                'semester_locations', 'semesters',
                // Leads and uncompleted forms.
                'lead_notes', 'lead_students', 'leads', 'incomplete_inquiry_notes', 'incomplete_inquiries',
                // Money.
                'parent_credit_entries', 'ledger_entries', 'stripe_webhook_events',
                // People: roles and relationships (the users rows themselves go below).
                'teacher_instruments', 'student_instruments', 'teacher_profiles', 'student_profiles',
                'parenthood', 'private_files',
            ] as $table) {
                $pdo->exec('DELETE FROM ' . $table);
            }
            $keep = array_values(array_filter(array_map(
                static fn($email) => strtolower(trim((string)$email)), $keepEmails
            ), static fn($email) => $email !== ''));
            $sql = 'DELETE FROM users WHERE is_developer = 0 AND id <> ?';
            if ($keep) {
                $sql .= ' AND (email IS NULL OR LOWER(email) NOT IN (' . implode(',', array_fill(0, count($keep), '?')) . '))';
            }
            $st = $pdo->prepare($sql);
            $st->execute(array_merge([$ctx->id], $keep));
            $deletedUsers = $st->rowCount();
            // Whoever is left is a clean admin with Maintenance access.
            $pdo->prepare('UPDATE users SET is_admin = 1, is_deleted = 0 WHERE is_developer = 1 OR id = ?')
                ->execute([$ctx->id]);
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
        Application::clearRolesCacheForTesting();
        ActivityLog::log($ctx, 'sample_data.reset', ['users_deleted' => $deletedUsers, 'accounts_kept_by_email' => count($keep)]);
        return ['label' => 'Reset sample tables', 'deleted' => $deletedUsers, 'created' => 0, 'updated' => 0, 'skipped' => 0];
    }

    /**
     * Leads come from a JSON file rather than a CSV because a lead is a
     * parent, their students, scheduling answers and a note history — three
     * shapes (registration, information request, uncompleted form) that do
     * not flatten into one row. Each goes through the same LeadManagement /
     * InquiryManagement calls the public forms and the Leads admin make.
     */
    private static function importLeads(UserContext $ctx, string $root, int $semesterId, string $relPath): array {
        $path = $root . '/' . $relPath;
        if (!is_file($path)) {
            throw new RuntimeException('Sample file missing: ' . $relPath);
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data)) {
            throw new InvalidArgumentException($relPath . ' is not valid JSON: ' . json_last_error_msg());
        }
        $created = 0;

        foreach ((array)($data['registration'] ?? []) as $i => $lead) {
            $leadId = LeadManagement::createLead(
                $ctx, $semesterId, (array)$lead['parent'], (array)$lead['students'],
                (array)($lead['scheduling'] ?? []), !empty($lead['installment_plan'])
            );
            if (!empty($lead['paid'])) {
                // A card payment through the embedded form: the PaymentIntent
                // is attached first, then the webhook records against it.
                $reference = 'pi_sample_' . $leadId;
                LeadManagement::attachPaymentIntent($ctx, $leadId, $reference);
                $row = LeadManagement::findLead($leadId);
                LeadManagement::recordLeadPayment($leadId, (int)$row['amount_due_now_cents'], $reference);
            }
            self::addLeadNotes($ctx, $leadId, (array)($lead['notes'] ?? []));
            $created++;
        }

        foreach ((array)($data['inquiries'] ?? []) as $lead) {
            $leadId = LeadManagement::createInquiryLead($ctx, (array)$lead['parent'], (array)$lead['student']);
            if (!empty($lead['details'])) {
                LeadManagement::updateInquiryDetails($ctx, $leadId, (array)$lead['details']);
            }
            self::addLeadNotes($ctx, $leadId, (array)($lead['notes'] ?? []));
            $created++;
        }

        foreach ((array)($data['incomplete'] ?? []) as $form) {
            if (($form['source'] ?? 'inquiry') === 'registration') {
                $draftId = InquiryManagement::recordRegistrationDraft($ctx, null, $form, 2);
                InquiryManagement::recordRegistrationStep($draftId, (int)($form['step'] ?? 2));
            } else {
                $contact = $form + ['confirm_email' => (string)($form['email'] ?? '')];
                $draftId = InquiryManagement::startInquiry($ctx, $contact);
                if (!empty($form['address'])) {
                    InquiryManagement::saveAddress($ctx, $draftId, (array)$form['address']);
                }
            }
            $created++;
        }

        return ['label' => $relPath, 'created' => $created, 'updated' => 0, 'skipped' => 0];
    }

    private static function addLeadNotes(UserContext $ctx, int $leadId, array $notes): void {
        foreach ($notes as $note) {
            LeadManagement::addLeadNote($ctx, $leadId, (string)($note['body'] ?? ''), $note['status'] ?? null);
        }
    }

    /** The semester-scoped files, in wizard order. The two schedule files only exist for fall. */
    public static function importSemesterFiles(UserContext $ctx, string $root, int $semesterId, string $dir): array {
        $context = ['semester_id' => $semesterId];
        $steps = [];
        $steps[] = self::importFile($ctx, $root, $dir . '/location_weekdays.csv', LocationWeekdaysCsvImport::class, $context);
        $steps[] = self::importFile($ctx, $root, $dir . '/location_dates.csv', LocationDatesCsvImport::class, $context);
        $steps[] = self::importFile($ctx, $root, $dir . '/location_teachers.csv', LocationTeachersCsvImport::class, $context);
        $steps[] = self::importFile($ctx, $root, $dir . '/hold_blocks.csv', HoldBlocksCsvImport::class, $context);
        if (is_file($root . '/' . $dir . '/semester_location_reservations.csv')) {
            $steps[] = self::importFile($ctx, $root, $dir . '/semester_location_reservations.csv', SemesterReservationsCsvImport::class, $context);
        }
        if (is_file($root . '/' . $dir . '/ledger_entries.csv')) {
            $steps[] = self::importFile($ctx, $root, $dir . '/ledger_entries.csv', LedgerEntriesCsvImport::class, $context);
        }
        return $steps;
    }

    /** Parse, auto-map by header name, validate (every row must pass), commit. */
    public static function importFile(UserContext $ctx, string $root, string $relPath, string $importer, array $context = []): array {
        $path = $root . '/' . $relPath;
        if (!is_file($path)) {
            throw new RuntimeException('Sample file missing: ' . $relPath);
        }
        $parsed = CsvImport::parseCsv((string)file_get_contents($path), ',');
        $mapping = CsvImport::suggestColumnMapping($parsed['headers'], $importer::targetFields());
        $rows = CsvImport::applyMapping($parsed['rows'], $mapping);
        $validated = $importer::validateRows($rows, $context);

        $problems = [];
        foreach ($validated as $entry) {
            if ($entry['status'] !== 'valid') {
                $problems[] = 'row ' . $entry['row'] . ': ' . implode(' ', $entry['messages']);
            }
        }
        if ($problems) {
            $shown = array_slice($problems, 0, 3);
            $more = count($problems) - count($shown);
            throw new InvalidArgumentException(
                $relPath . ' has ' . count($problems) . ' invalid row' . (count($problems) === 1 ? '' : 's')
                . ' (' . implode('; ', $shown) . ($more > 0 ? '; and ' . $more . ' more' : '') . ').'
            );
        }

        $summary = $importer::commit($ctx, $validated, $context);
        return [
            'label' => $relPath,
            'created' => (int)($summary['created'] ?? 0),
            'updated' => (int)($summary['updated'] ?? 0),
            'skipped' => (int)($summary['skipped'] ?? 0),
        ];
    }

    /**
     * Create the semester (with the sample pricing) and attach both sample
     * locations — or, on a re-run, reuse the one that already exists.
     * Returns [semesterId, stepSummary].
     */
    private static function ensureSemester(UserContext $ctx, array $spec, array $locationIds): array {
        $label = ucfirst($spec['season']) . ' ' . $spec['year'] . ' semester';
        $existing = self::findSemester($spec['season'], (int)$spec['year']);
        if ($existing) {
            $id = (int)$existing['id'];
            SemesterManagement::setActiveLocations($ctx, $id, $locationIds);
            return [$id, ['label' => $label, 'created' => 0, 'updated' => 0, 'skipped' => 1]];
        }
        $id = SemesterManagement::createSemester(
            $ctx, $spec['season'], (int)$spec['year'], $spec['start'], $spec['end'], self::PRICING,
            SemesterManagement::midpointDate($spec['start'], $spec['end'])
        );
        SemesterManagement::setActiveLocations($ctx, $id, $locationIds);
        return [$id, ['label' => $label, 'created' => 1, 'updated' => 0, 'skipped' => 0]];
    }

    public static function findSemester(string $season, int $year): ?array {
        foreach (SemesterManagement::listSemesters() as $semester) {
            if ((string)$semester['season'] === $season && (int)$semester['year'] === $year) {
                return $semester;
            }
        }
        return null;
    }

    /** Ids of the two sample locations, by name (other locations may exist). */
    private static function sampleLocationIds(): array {
        $ids = [];
        foreach (LocationManagement::all(true) as $location) {
            if (in_array((string)$location['name'], self::LOCATION_NAMES, true)) {
                $ids[] = (int)$location['id'];
            }
        }
        if (count($ids) !== count(self::LOCATION_NAMES)) {
            throw new RuntimeException('Expected the sample locations ' . implode(' and ', self::LOCATION_NAMES) . ' to exist after importing general/locations.csv.');
        }
        return $ids;
    }
}
