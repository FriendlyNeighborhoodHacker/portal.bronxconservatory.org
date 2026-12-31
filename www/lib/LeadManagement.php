<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/UserManagement.php';
require_once __DIR__ . '/StudentTeacherManagement.php';
require_once __DIR__ . '/InstrumentCatalog.php';
require_once __DIR__ . '/SemesterManagement.php';

/**
 * Leads: submissions from either public form — the registration wizard
 * (source 'registration', which quotes and may take payment) or the
 * information request (source 'inquiry', which asks about interest and never
 * quotes). Deliberately quarantined from live data — a lead only becomes real
 * users / student profiles / reservations when an admin runs convertLead()
 * from Admin > Leads. Payments made at registration time are held on the lead
 * and moved to a student's ledger during conversion.
 */
class LeadManagement {

    public const STATUSES = ['new', 'contacted', 'scheduled', 'converted', 'declined'];

    public const STATUS_LABELS = [
        'new' => 'New',
        'contacted' => 'Contacted',
        'scheduled' => 'Scheduled',
        'converted' => 'Converted',
        'declined' => 'Declined',
    ];

    // The default Leads view: everyone still worth working. Converted and
    // declined leads are done, so they stay out of the way until asked for.
    public const ACTIVE_STATUSES = ['new', 'contacted', 'scheduled'];

    public const SOURCES = ['registration', 'inquiry'];

    public const SOURCE_LABELS = [
        'registration' => 'Registration',
        'inquiry' => 'Info Request',
    ];

    // The wizard's instrument choices, verbatim from the paper/WuFoo form.
    // "Cello/Bass" is resolved to a real instruments row at convert time.
    public const INSTRUMENT_CHOICES = ['Voice', 'Piano', 'Violin', 'Viola', 'Guitar', 'Cello/Bass'];

    public const LESSON_LENGTHS = [30, 60];

    public const AVAILABILITY_BLOCKS = [
        '9-11' => '9:00AM–11:00AM',
        '11-1' => '11:00AM–1:00PM',
        '1-3' => '1:00PM–3:00PM',
        '3-5' => '3:00PM–5:00PM',
        '5-7' => '5:00PM–7:00PM',
    ];

    // ===== Information-request vocabularies =====
    // The inquiry form asks what a family is curious about, so its instrument
    // list is wider (and multi-select) than the registration wizard's, where a
    // single instrument is being signed up for. "Other" carries a free-text
    // companion field rather than sitting inside the JSON array, which keeps
    // the array a closed, validatable vocabulary.

    public const INQUIRY_INSTRUMENT_INTERESTS = [
        'Piano', 'Violin', 'Cello', 'Voice', 'Viola', 'Bass', 'Guitar', 'Guitar Ensemble', 'Other',
    ];

    public const OWNED_INSTRUMENT_CHOICES = [
        'Bass', 'Percussion', 'Violin/Viola', 'Guitar', 'Cello', 'Piano', 'Other',
    ];

    public const ENROLLMENT_STATUSES = [
        'new' => 'New student',
        'continuing' => 'Continuing student',
    ];

    public const THEORY_INTEREST_LABELS = [
        'yes' => 'Yes',
        'no' => 'No',
        'need_info' => 'Need more information',
    ];

    public const THEORY_KNOWLEDGE_LABELS = [
        'none' => 'None',
        'beginner' => 'Beginner (Note reading, Clefs, Basic Rhythm)',
        'intermediate' => 'Intermediate (Scales, Intervals, Key Signatures, Triads)',
        'advanced' => 'Advanced (Four Part Harmony, Roman Numeral Analysis, Musical Form, Composition)',
    ];

    private static function pdo(): PDO {
        return pdo();
    }

    // ===== Pricing =====

    /** The Location preference a family picks to study online (no day or time asked). */
    public const ONLINE_LOCATION_PREFERENCE = 'Online Lessons';

    /**
     * Bronx resident, as far as an address can tell: the city is "Bronx"
     * (any case, "The Bronx" too), or the ZIP's first five digits are
     * 10451-10475 — the Bronx's ZIP codes.
     */
    public static function isBronxResident(string $city, string $zip): bool {
        require_once __DIR__ . '/Residency.php';
        return Residency::isBronxAddress($city, $zip);
    }

    /**
     * The registration fee is one per family per semester. Has the family
     * registering with this email already covered it for this semester? Yes
     * when either:
     *   - the email belongs to an account whose family (the person, or any of
     *     their children) has been charged the fee this semester; or
     *   - an earlier registration with the same email for this semester has
     *     been paid (a first child registered, not yet converted by staff).
     * $excludeLeadId: the lead being (re)submitted, which must not count
     * itself. A family returning for a NEW semester pays that semester's fee.
     */
    public static function registrationFeeAlreadyCovered(string $email, int $semesterId, ?int $excludeLeadId = null): bool {
        $email = strtolower(trim($email));
        if ($email === '' || $semesterId <= 0) {
            return false;
        }
        $st = self::pdo()->prepare(
            "SELECT COUNT(*) FROM leads
             WHERE LOWER(email) = ? AND semester_id = ? AND source = 'registration'
               AND amount_paid_cents > 0 AND id <> ?"
        );
        $st->execute([$email, $semesterId, (int)$excludeLeadId]);
        if ((int)$st->fetchColumn() > 0) {
            return true;
        }
        require_once __DIR__ . '/UserManagement.php';
        require_once __DIR__ . '/Billing.php';
        $user = UserManagement::findByEmailAnyState($email);
        return $user && empty($user['is_deleted'])
            && Billing::familyRegistrationFeeCharged((int)$user['id'], $semesterId);
    }

    /** Each availability block's span, in hours on a 24-hour clock. */
    public const AVAILABILITY_BLOCK_HOURS = [
        '9-11' => [9, 11],
        '11-1' => [11, 13],
        '1-3' => [13, 15],
        '3-5' => [15, 17],
        '5-7' => [17, 19],
    ];

    /**
     * The days each in-person location teaches, and its hours on each (24-hour
     * clock, fractions allowed: 15.5 is 3:30pm), as offered on the registration
     * form. A location not listed here (a returning student's other site,
     * "Same locations as now") puts no limit on the days or times.
     */
    public const LOCATION_HOURS = [
        'Bronx Community College' => [
            'Saturday' => [9, 18],
        ],
        'Access Bronx Charter School' => [
            'Saturday' => [9, 14],
            'Tuesday' => [15, 18],
            'Thursday' => [15, 18],
        ],
    ];

    /**
     * The availability blocks open at a location on a day: those overlapping
     * its hours at all, since a family checks times they can attend "in whole
     * or in part". Every block at a location that isn't listed; none on a
     * day a listed location doesn't teach.
     */
    public static function blocksOffered(string $location, string $day): array {
        if (!isset(self::LOCATION_HOURS[$location])) {
            return array_keys(self::AVAILABILITY_BLOCKS);
        }
        $hours = self::LOCATION_HOURS[$location][$day] ?? null;
        if ($hours === null) {
            return [];
        }
        return array_keys(array_filter(self::AVAILABILITY_BLOCK_HOURS,
            fn($block) => $block[0] < $hours[1] && $block[1] > $hours[0]));
    }

    /**
     * Location → day → open blocks, for the registration form's script.
     * @return array<string, array<string, string[]>>
     */
    public static function locationBlocks(): array {
        $map = [];
        foreach (self::LOCATION_HOURS as $location => $days) {
            foreach (array_keys($days) as $day) {
                $map[$location][$day] = self::blocksOffered($location, $day);
            }
        }
        return $map;
    }

    /** The preferred days that the chosen location does not teach on. */
    public static function daysNotOffered(array $scheduling): array {
        $days = self::LOCATION_HOURS[(string)($scheduling['location_preference'] ?? '')] ?? null;
        if ($days === null) {
            return [];
        }
        return array_values(array_diff((array)($scheduling['preferred_days'] ?? []), array_keys($days)));
    }

    /**
     * The checked availability blocks the chosen location is closed for on
     * every chosen day (on any of its days when no day is chosen).
     */
    public static function blocksNotOffered(array $scheduling): array {
        $location = (string)($scheduling['location_preference'] ?? '');
        $days = self::LOCATION_HOURS[$location] ?? null;
        if ($days === null) {
            return [];
        }
        $chosen = array_intersect((array)($scheduling['preferred_days'] ?? []), array_keys($days)) ?: array_keys($days);
        $open = [];
        foreach ($chosen as $day) {
            $open = array_merge($open, self::blocksOffered($location, $day));
        }
        return array_values(array_diff((array)($scheduling['availability_blocks'] ?? []), $open));
    }

    public static function wantsOnlineLessons(array $scheduling): bool {
        return (string)($scheduling['location_preference'] ?? '') === self::ONLINE_LOCATION_PREFERENCE;
    }

    /**
     * Which rate a registration is quoted at: the non-resident / online fees
     * for a family outside the Bronx, and for anyone studying online (the
     * semester has ONE fee set for "non-residents and/or online students").
     */
    public static function usesNonresidentPricing(array $family, array $scheduling = []): bool {
        return self::wantsOnlineLessons($scheduling)
            || !self::isBronxResident((string)($family['address_city'] ?? ''), (string)($family['address_zip'] ?? ''));
    }

    /**
     * The itemized quote for a set of students, from the semester's pricing.
     * $students: [['first_name','instrument','lesson_length_minutes','guitar_ensemble'], ...]
     * Returns ['lines' => [['label','amount_cents'],...], 'total_cents', 'due_now_cents'].
     *
     * Registration fee once per family; per student: tuition (30/60) plus one
     * recital fee per lesson block (private lesson = one block, ensemble = a
     * second block); installment plan adds its fee. Due now = everything for
     * full pay; for installment, all fees plus half of each tuition line.
     * $nonresident prices tuition at the non-resident / online rate (see
     * usesNonresidentPricing) and says so on each tuition line; the
     * registration, recital and installment fees are the same for everyone.
     * $waiveRegistration: the family has already covered this semester's
     * registration fee (registrationFeeAlreadyCovered) — the line stays on
     * the quote at $0 so they can see it was not forgotten.
     */
    public static function priceQuote(int $semesterId, array $students, bool $installmentPlan, bool $nonresident = false, bool $waiveRegistration = false): array {
        $semester = SemesterManagement::find($semesterId);
        if (!$semester) {
            throw new NotFoundException('Semester not found.');
        }
        $lines = [];
        $tuitionCents = 0;
        $feeCents = 0;

        $registration = SemesterManagement::registrationFeeCents($semester);
        if ($registration > 0 && $waiveRegistration) {
            $lines[] = [
                'label' => 'Registration fee — waived (one per family per semester; yours is already paid)',
                'amount_cents' => 0,
            ];
        } elseif ($registration > 0) {
            $lines[] = ['label' => 'Registration fee (one per family per semester)', 'amount_cents' => $registration];
            $feeCents += $registration;
        }

        $recital = SemesterManagement::recitalFeeCents($semester);
        $nonresident = $nonresident && SemesterManagement::hasNonresidentPricing($semester);
        $rateNote = $nonresident ? ', non-resident / online rate' : '';
        foreach ($students as $student) {
            $name = trim((string)($student['first_name'] ?? '')) ?: 'Student';
            $length = (int)($student['lesson_length_minutes'] ?? 30);
            $tuition = SemesterManagement::lessonFeeCents($semester, $length, $nonresident);
            $lines[] = [
                'label' => $name . ' — ' . $length . '-minute private lessons (full semester' . $rateNote . ')',
                'amount_cents' => $tuition,
            ];
            $tuitionCents += $tuition;
            if ($recital > 0) {
                $lines[] = ['label' => $name . ' — Recital & Logistics fee', 'amount_cents' => $recital];
                $feeCents += $recital;
            }

            if (!empty($student['guitar_ensemble'])) {
                $ensemble = SemesterManagement::guitarEnsembleFeeCents($semester, $nonresident);
                $lines[] = [
                    'label' => $name . ' — Guitar Ensemble (full semester' . $rateNote . ')',
                    'amount_cents' => $ensemble,
                ];
                $tuitionCents += $ensemble;
                if ($recital > 0) {
                    $lines[] = ['label' => $name . ' — Recital & Logistics fee (Guitar Ensemble)', 'amount_cents' => $recital];
                    $feeCents += $recital;
                }
            }
        }

        if ($installmentPlan) {
            $installmentFee = SemesterManagement::installmentPlanFeeCents($semester);
            if ($installmentFee > 0) {
                $lines[] = ['label' => 'Installment plan fee', 'amount_cents' => $installmentFee];
                $feeCents += $installmentFee;
            }
        }

        $total = $tuitionCents + $feeCents;
        // Installment: all fees now + half the tuition now (round up the odd cent).
        $dueNow = $installmentPlan ? $feeCents + intdiv($tuitionCents + 1, 2) : $total;

        return ['lines' => $lines, 'total_cents' => $total, 'due_now_cents' => $dueNow];
    }

    // ===== Create (public wizard; $ctx is null) =====

    /**
     * Persist a completed wizard submission as a lead + its students, with
     * the quote frozen as computed right now. Throws InvalidArgumentException
     * on bad input (callers flash the message back to the form).
     *
     * $replaceLeadId: the family went Back from checkout and changed an
     * answer — rewrite that lead (same id, so staff notes stay) instead of
     * making a second one. Only an unpaid, unconverted registration lead can
     * be rewritten.
     *
     * $reregistration: set when a signed-in family is renewing (see
     * ReregistrationManagement) — ['family_user_id' => int,
     * 'keeps_current_lessons' => bool]. The students then also carry
     * 'existing_student_user_id' and 'renewed_reservation_id'.
     */
    public static function createLead(?UserContext $ctx, ?int $semesterId, array $parent, array $students, array $scheduling, bool $installmentPlan, ?int $replaceLeadId = null, ?array $reregistration = null): int {
        if ($replaceLeadId !== null) {
            $old = self::findLead($replaceLeadId);
            if (!$old || !self::canFamilyStillEdit($old)) {
                throw new InvalidArgumentException('This registration can no longer be changed online. Please call us.');
            }
        }
        $first = trim((string)($parent['first_name'] ?? ''));
        $last = trim((string)($parent['last_name'] ?? ''));
        $email = strtolower(trim((string)($parent['email'] ?? '')));
        $phone = trim((string)($parent['phone'] ?? ''));
        if ($first === '' || $last === '') {
            throw new InvalidArgumentException('Parent first and last name are required.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid email address is required.');
        }
        if (strlen(preg_replace('/\D/', '', $phone)) < 10) {
            throw new InvalidArgumentException('A valid phone number is required.');
        }

        $cleanStudents = [];
        foreach ($students as $student) {
            $sFirst = trim((string)($student['first_name'] ?? ''));
            $sLast = trim((string)($student['last_name'] ?? ''));
            if ($sFirst === '' && $sLast === '') {
                continue;
            }
            if ($sFirst === '' || $sLast === '') {
                throw new InvalidArgumentException('Each student needs both a first and last name.');
            }
            $instrument = (string)($student['instrument'] ?? '');
            if (!in_array($instrument, self::INSTRUMENT_CHOICES, true)) {
                throw new InvalidArgumentException('Please choose an instrument for ' . $sFirst . '.');
            }
            $length = (int)($student['lesson_length_minutes'] ?? 0);
            if (!in_array($length, self::LESSON_LENGTHS, true)) {
                throw new InvalidArgumentException('Please choose a lesson length for ' . $sFirst . '.');
            }
            $cleanStudents[] = [
                'first_name' => $sFirst,
                'last_name' => $sLast,
                'class_of' => self::normalizeClassOf($student['class_of'] ?? null),
                'instrument' => $instrument,
                'lesson_length_minutes' => $length,
                'guitar_ensemble' => !empty($student['guitar_ensemble']) ? 1 : 0,
                'existing_student_user_id' => $reregistration
                    ? ((int)($student['existing_student_user_id'] ?? 0) ?: null) : null,
                'renewed_reservation_id' => $reregistration
                    ? ((int)($student['renewed_reservation_id'] ?? 0) ?: null) : null,
            ];
        }
        if (!$cleanStudents) {
            throw new InvalidArgumentException('At least one student is required.');
        }

        // Online students give no day or time; anything left over from an
        // earlier in-person answer is dropped.
        if (self::wantsOnlineLessons($scheduling)) {
            $scheduling['preferred_days'] = [];
            $scheduling['availability_blocks'] = [];
        }
        $nonresident = self::usesNonresidentPricing($parent, $scheduling);
        $waiveRegistration = $semesterId !== null
            && self::registrationFeeAlreadyCovered($email, (int)$semesterId, $replaceLeadId);
        $quote = self::priceQuote($semesterId, $cleanStudents, $installmentPlan, $nonresident, $waiveRegistration);

        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            if ($replaceLeadId !== null) {
                // Clear the row down to what the INSERT below would have
                // written, then let the shared UPDATE fill it in.
                $pdo->prepare('DELETE FROM lead_students WHERE lead_id = ?')->execute([$replaceLeadId]);
            }
            $pdo->prepare($replaceLeadId !== null
                ? 'UPDATE leads SET
                     semester_id = ?, parent_first_name = ?, parent_last_name = ?, email = ?, phone = ?, sms_consent = ?,
                     address_street_1 = ?, address_street_2 = ?, address_city = ?, address_state = ?, address_zip = ?,
                     location_preference = ?, preferred_days = ?, availability_blocks = ?, scheduling_notes = ?,
                     installment_plan = ?, nonresident_pricing = ?, quote_json = ?,
                     amount_quoted_cents = ?, amount_due_now_cents = ?
                   WHERE id = ' . (int)$replaceLeadId
                : 'INSERT INTO leads
                   (semester_id, status, source, parent_first_name, parent_last_name, email, phone, sms_consent,
                    address_country, address_street_1, address_street_2, address_city, address_state, address_zip,
                    location_preference, preferred_days, availability_blocks, scheduling_notes,
                    policies_agreed_at, installment_plan, nonresident_pricing, quote_json,
                    amount_quoted_cents, amount_due_now_cents)
                 VALUES (?,\'new\',\'registration\',?,?,?,?,?,\'United States\',?,?,?,?,?,?,?,?,?,NOW(),?,?,?,?,?)'
            )->execute([
                $semesterId,
                $first,
                $last,
                $email,
                $phone,
                !empty($parent['sms_consent']) ? 1 : 0,
                trim((string)($parent['address_street_1'] ?? '')),
                self::orNull($parent['address_street_2'] ?? null),
                trim((string)($parent['address_city'] ?? '')),
                trim((string)($parent['address_state'] ?? '')),
                trim((string)($parent['address_zip'] ?? '')),
                self::orNull($scheduling['location_preference'] ?? null),
                json_encode(array_values((array)($scheduling['preferred_days'] ?? []))),
                json_encode(array_values((array)($scheduling['availability_blocks'] ?? []))),
                self::orNull($scheduling['notes'] ?? null),
                $installmentPlan ? 1 : 0,
                $nonresident ? 1 : 0,
                json_encode($quote['lines']),
                $quote['total_cents'],
                $quote['due_now_cents'],
            ]);
            $leadId = $replaceLeadId ?? (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE leads SET reregistering_family_user_id = ?, keeps_current_lessons = ? WHERE id = ?')
                ->execute([
                    $reregistration ? (int)$reregistration['family_user_id'] : null,
                    !empty($reregistration['keeps_current_lessons']) ? 1 : 0,
                    $leadId,
                ]);

            $insert = $pdo->prepare(
                'INSERT INTO lead_students (lead_id, first_name, last_name, class_of, instrument, lesson_length_minutes, guitar_ensemble,
                                            existing_student_user_id, renewed_reservation_id)
                 VALUES (?,?,?,?,?,?,?,?,?)'
            );
            foreach ($cleanStudents as $student) {
                $insert->execute([
                    $leadId, $student['first_name'], $student['last_name'], $student['class_of'],
                    $student['instrument'], $student['lesson_length_minutes'], $student['guitar_ensemble'],
                    $student['existing_student_user_id'], $student['renewed_reservation_id'],
                ]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        self::log($ctx, $replaceLeadId !== null ? 'lead.resubmitted' : 'lead.created', [
            'lead_id' => $leadId,
            'semester_id' => $semesterId,
            'student_count' => count($cleanStudents),
            'amount_quoted_cents' => $quote['total_cents'],
        ]);
        return $leadId;
    }

    /**
     * Can the family still change this registration from the wizard (Back
     * from checkout)? Not once money has been taken or staff have converted it.
     */
    public static function canFamilyStillEdit(array $lead): bool {
        if ((string)($lead['source'] ?? '') !== 'registration'
            || (int)($lead['amount_paid_cents'] ?? 0) > 0
            || !empty($lead['converted_at'])) {
            return false;
        }
        $st = self::pdo()->prepare(
            'SELECT COUNT(*) FROM lead_students WHERE lead_id = ? AND converted_student_user_id IS NOT NULL'
        );
        $st->execute([(int)$lead['id']]);
        return (int)$st->fetchColumn() === 0;
    }

    // ===== Reads =====

    public static function findLead(int $leadId): ?array {
        $st = self::pdo()->prepare(
            'SELECT l.*, s.season, s.year
             FROM leads l LEFT JOIN semesters s ON s.id = l.semester_id
             WHERE l.id = ? LIMIT 1'
        );
        $st->execute([$leadId]);
        $row = $st->fetch();
        return $row ?: null;
    }

    public static function studentsForLead(int $leadId): array {
        $st = self::pdo()->prepare('SELECT * FROM lead_students WHERE lead_id = ? ORDER BY id');
        $st->execute([$leadId]);
        return $st->fetchAll();
    }

    /**
     * The students of many leads in one query, as [lead_id => rows]. The queue
     * page uses this instead of one studentsForLead() per row, so listing a
     * page of leads costs two queries however long the queue grows.
     */
    public static function studentsForLeads(array $leadIds): array {
        $ids = array_values(array_unique(array_map('intval', $leadIds)));
        if (!$ids) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $st = self::pdo()->prepare(
            "SELECT * FROM lead_students WHERE lead_id IN ($placeholders) ORDER BY lead_id, id"
        );
        $st->execute($ids);
        $byLead = [];
        foreach ($st->fetchAll() as $row) {
            $byLead[(int)$row['lead_id']][] = $row;
        }
        return $byLead;
    }

    /**
     * One page of queue rows, newest first, each with its students attached.
     *
     * $filters: ['statuses' => string[], 'source' => string]. An omitted or
     * empty value means "no restriction", so listLeads() with no arguments is
     * still every lead. Mirrors ActivityLog::list()'s shape.
     */
    public static function listLeads(array $filters = [], int $limit = 25, int $offset = 0): array {
        $params = [];
        $where = self::leadFilterSql($filters, $params);
        // MySQL will not bind LIMIT/OFFSET with emulated prepares off, so they
        // are clamped ints interpolated into the SQL instead.
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);

        $st = self::pdo()->prepare(
            'SELECT l.*, s.season, s.year
             FROM leads l LEFT JOIN semesters s ON s.id = l.semester_id'
            . $where
            . " ORDER BY l.created_at DESC, l.id DESC LIMIT $limit OFFSET $offset"
        );
        $st->execute($params);
        $leads = $st->fetchAll();

        $byLead = self::studentsForLeads(array_column($leads, 'id'));
        foreach ($leads as &$lead) {
            $lead['students'] = $byLead[(int)$lead['id']] ?? [];
        }
        return $leads;
    }

    /** How many leads the same filters match — the pager's denominator. */
    public static function countLeads(array $filters = []): int {
        $params = [];
        $st = self::pdo()->prepare('SELECT COUNT(*) FROM leads l' . self::leadFilterSql($filters, $params));
        $st->execute($params);
        return (int)$st->fetchColumn();
    }

    /** Per-status counts for the filter tabs, zero-filled. $filters may narrow by source. */
    public static function statusCounts(array $filters = []): array {
        $counts = array_fill_keys(self::STATUSES, 0);
        $params = [];
        // Only the source narrows these — a status filter would make each tab
        // count itself.
        $where = self::leadFilterSql(['source' => $filters['source'] ?? null], $params);
        $st = self::pdo()->prepare('SELECT l.status, COUNT(*) AS n FROM leads l' . $where . ' GROUP BY l.status');
        $st->execute($params);
        foreach ($st->fetchAll() as $row) {
            $counts[(string)$row['status']] = (int)$row['n'];
        }
        return $counts;
    }

    // The shared WHERE clause behind listLeads/countLeads/statusCounts.
    // Unknown statuses and sources are dropped rather than passed through, so
    // a hand-edited query string can only ever widen the view, never error.
    private static function leadFilterSql(array $filters, array &$params): string {
        $where = [];

        $statuses = array_values(array_filter(
            (array)($filters['statuses'] ?? []),
            fn($s) => in_array($s, self::STATUSES, true)
        ));
        if ($statuses) {
            $where[] = 'l.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
            array_push($params, ...$statuses);
        }

        $source = (string)($filters['source'] ?? '');
        if (in_array($source, self::SOURCES, true)) {
            $where[] = 'l.source = ?';
            $params[] = $source;
        }

        return $where ? ' WHERE ' . implode(' AND ', $where) : '';
    }

    // ===== Admin updates =====

    public static function updateStatus(?UserContext $ctx, int $leadId, string $status): void {
        self::assertAdmin($ctx);
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Unknown lead status: ' . $status);
        }
        self::pdo()->prepare('UPDATE leads SET status = ? WHERE id = ?')->execute([$status, $leadId]);
        self::log($ctx, 'lead.status_changed', ['lead_id' => $leadId, 'status' => $status]);
    }

    // ===== Internal notes (append-only history) =====

    /**
     * Append a note to a lead's history, optionally moving its status in the
     * same save. Notes are never updated or deleted, so two admins working the
     * same lead cannot clobber each other's record of what was said.
     *
     * The note and the status change commit together, so the history can never
     * disagree with the lead. An empty body is allowed only when the status
     * actually changes — the row then stands as the record of that transition.
     * Returns the new lead_notes id.
     */
    public static function addLeadNote(?UserContext $ctx, int $leadId, string $body, ?string $newStatus = null): int {
        self::assertAdmin($ctx);
        $lead = self::findLead($leadId);
        if (!$lead) {
            throw new NotFoundException('Lead not found.');
        }
        if ($newStatus !== null && $newStatus !== '' && !in_array($newStatus, self::STATUSES, true)) {
            throw new InvalidArgumentException('Unknown lead status: ' . $newStatus);
        }

        $body = trim($body);
        $statusChanged = $newStatus !== null && $newStatus !== '' && $newStatus !== (string)$lead['status'];
        if ($body === '' && !$statusChanged) {
            throw new InvalidArgumentException('Write a note, or change the status.');
        }

        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            if ($statusChanged) {
                $pdo->prepare('UPDATE leads SET status = ? WHERE id = ?')->execute([$newStatus, $leadId]);
            }
            $pdo->prepare(
                'INSERT INTO lead_notes (lead_id, created_by_user_id, body, status_after) VALUES (?,?,?,?)'
            )->execute([$leadId, $ctx->id, $body, $statusChanged ? $newStatus : null]);
            $noteId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        self::log($ctx, 'lead.note_added', [
            'lead_id' => $leadId, 'lead_note_id' => $noteId, 'status_changed' => $statusChanged,
        ]);
        if ($statusChanged) {
            // Emitted separately so this action keeps the same meaning in the
            // activity log whichever screen made the change.
            self::log($ctx, 'lead.status_changed', ['lead_id' => $leadId, 'status' => $newStatus]);
        }
        return $noteId;
    }

    /** Leave staff a note that no person wrote (author NULL). */
    public static function addSystemNote(int $leadId, string $body): void {
        self::pdo()->prepare('INSERT INTO lead_notes (lead_id, body) VALUES (?,?)')->execute([$leadId, $body]);
        self::log(null, 'lead.note_added', ['lead_id' => $leadId, 'system' => true]);
    }

    /**
     * A lead's notes, oldest first, with author names joined. A NULL author is
     * a note carried over from the old single admin_notes column, which never
     * recorded who wrote it.
     */
    public static function notesForLead(int $leadId): array {
        $st = self::pdo()->prepare(
            'SELECT n.*, u.first_name AS author_first_name, u.last_name AS author_last_name
             FROM lead_notes n
             LEFT JOIN users u ON u.id = n.created_by_user_id
             WHERE n.lead_id = ?
             ORDER BY n.created_at, n.id'
        );
        $st->execute([$leadId]);
        return $st->fetchAll();
    }

    // ===== Stripe =====

    public static function attachCheckoutSession(?UserContext $ctx, int $leadId, string $sessionId): void {
        self::pdo()->prepare('UPDATE leads SET stripe_checkout_session_id = ? WHERE id = ?')
            ->execute([$sessionId, $leadId]);
        self::log($ctx, 'lead.checkout_session_attached', ['lead_id' => $leadId]);
    }

    // The PaymentIntent behind the registration form's embedded card fields.
    // Recorded up front so a payment can be matched back to its lead whether
    // the news arrives by webhook or by the browser returning.
    public static function attachPaymentIntent(?UserContext $ctx, int $leadId, string $paymentIntentId): void {
        self::pdo()->prepare('UPDATE leads SET stripe_payment_intent_id = ? WHERE id = ?')
            ->execute([$paymentIntentId, $leadId]);
        self::log($ctx, 'lead.payment_intent_attached', ['lead_id' => $leadId]);
    }

    // The reference a payment is keyed by: the PaymentIntent for the
    // embedded card form, or a Checkout Session for anything still in flight
    // from the hosted-checkout era.
    public static function paymentReference(array $lead): string {
        $intent = trim((string)($lead['stripe_payment_intent_id'] ?? ''));
        return $intent !== '' ? $intent : trim((string)($lead['stripe_checkout_session_id'] ?? ''));
    }

    /**
     * Record a completed Stripe payment on the lead. Idempotent: the guarded
     * UPDATE only fires while the session matches and nothing has been
     * recorded yet, so webhook + return-page races are harmless. Returns
     * whether this call recorded the payment.
     */
    public static function recordLeadPayment(int $leadId, int $amountCents, string $reference, ?string $paymentIntentId = null): bool {
        if ($amountCents <= 0 || trim($reference) === '') {
            return false;
        }
        // $reference is whichever Stripe object the payment came through —
        // the PaymentIntent (embedded card form) or a Checkout Session — and
        // has to already be on the lead, so a stray webhook cannot mark an
        // unrelated registration paid.
        $st = self::pdo()->prepare(
            'UPDATE leads
             SET amount_paid_cents = ?,
                 stripe_payment_intent_id = COALESCE(?, stripe_payment_intent_id),
                 paid_at = NOW()
             WHERE id = ? AND amount_paid_cents = 0
               AND (stripe_payment_intent_id = ? OR stripe_checkout_session_id = ?)'
        );
        $st->execute([$amountCents, $paymentIntentId, $leadId, $reference, $reference]);
        $recorded = $st->rowCount() > 0;
        if ($recorded) {
            self::log(null, 'lead.payment_recorded', [
                'lead_id' => $leadId,
                'amount_cents' => $amountCents,
                'reference' => $reference,
            ]);
            // An unchanged re-registration paid in full needs nobody's
            // decision: its lessons are confirmed now.
            require_once __DIR__ . '/ReregistrationManagement.php';
            ReregistrationManagement::confirmPaidLead($leadId);
        }
        return $recorded;
    }

    public static function findLeadByCheckoutSession(string $sessionId): ?array {
        if (trim($sessionId) === '') {
            return null;
        }
        $st = self::pdo()->prepare('SELECT * FROM leads WHERE stripe_checkout_session_id = ? LIMIT 1');
        $st->execute([$sessionId]);
        $row = $st->fetch();
        return $row ?: null;
    }

    // ===== Information-request leads =====

    /**
     * Create the lead behind a completed page 3 of the information request:
     * one leads row (source 'inquiry', no semester, nothing quoted) plus
     * exactly one lead_students row. Called from
     * InquiryManagement::promoteToLead() inside its transaction, so this
     * method deliberately opens none of its own.
     *
     * $parent is the uncompleted-form row being promoted; $student is
     * ['first_name','last_name','age','enrollment_status',
     *  'instruments_of_interest' => string[], 'instruments_other'].
     */
    public static function createInquiryLead(?UserContext $ctx, array $parent, array $student): int {
        $first = trim((string)($parent['first_name'] ?? ''));
        $last = trim((string)($parent['last_name'] ?? ''));
        $email = strtolower(trim((string)($parent['email'] ?? '')));
        if ($first === '' || $last === '') {
            throw new InvalidArgumentException('Please give the parent or guardian first and last name.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('That email address does not look right.');
        }

        $pdo = self::pdo();
        $pdo->prepare(
            'INSERT INTO leads
               (status, source, parent_first_name, parent_last_name, email, phone,
                sms_consent, newsletter_opt_in,
                address_country, address_street_1, address_street_2, address_city, address_state, address_zip)
             VALUES (\'new\',\'inquiry\',?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $first,
            $last,
            $email,
            trim((string)($parent['phone'] ?? '')),
            !empty($parent['sms_consent']) ? 1 : 0,
            !empty($parent['newsletter_opt_in']) ? 1 : 0,
            self::orNull($parent['address_country'] ?? null),
            self::orNull($parent['address_street_1'] ?? null),
            self::orNull($parent['address_street_2'] ?? null),
            self::orNull($parent['address_city'] ?? null),
            self::orNull($parent['address_state'] ?? null),
            self::orNull($parent['address_zip'] ?? null),
        ]);
        $leadId = (int)$pdo->lastInsertId();
        self::writeInquiryStudent($leadId, $student);

        self::log($ctx, 'lead.created', ['lead_id' => $leadId, 'source' => 'inquiry', 'student_count' => 1]);
        return $leadId;
    }

    /**
     * Re-save page 1 against a lead that already exists. Once page 3 has
     * promoted the uncompleted form, the lead IS the record — a visitor who
     * goes back and fixes their email must fix it there, or the confirmation
     * would go to the wrong address.
     */
    public static function updateInquiryContact(?UserContext $ctx, int $leadId, array $contact): void {
        $email = strtolower(trim((string)($contact['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('That email address does not look right.');
        }
        self::pdo()->prepare(
            'UPDATE leads SET
               parent_first_name = ?, parent_last_name = ?, email = ?, phone = ?,
               sms_consent = ?, newsletter_opt_in = ?
             WHERE id = ?'
        )->execute([
            trim((string)($contact['first_name'] ?? '')),
            trim((string)($contact['last_name'] ?? '')),
            $email,
            trim((string)($contact['phone'] ?? '')),
            !empty($contact['sms_consent']) ? 1 : 0,
            !empty($contact['newsletter_opt_in']) ? 1 : 0,
            $leadId,
        ]);
        self::log($ctx, 'lead.inquiry_contact_saved', ['lead_id' => $leadId]);
    }

    /** Re-save page 2 against an already-promoted lead. See updateInquiryContact(). */
    public static function updateInquiryAddress(?UserContext $ctx, int $leadId, array $address): void {
        self::pdo()->prepare(
            'UPDATE leads SET
               address_country = ?, address_street_1 = ?, address_street_2 = ?,
               address_city = ?, address_state = ?, address_zip = ?
             WHERE id = ?'
        )->execute([
            self::orNull($address['address_country'] ?? null),
            self::orNull($address['address_street_1'] ?? null),
            self::orNull($address['address_street_2'] ?? null),
            self::orNull($address['address_city'] ?? null),
            self::orNull($address['address_state'] ?? null),
            self::orNull($address['address_zip'] ?? null),
            $leadId,
        ]);
        self::log($ctx, 'lead.inquiry_address_saved', ['lead_id' => $leadId]);
    }

    /**
     * Re-save the single student on an inquiry lead. Backs the Back-then-
     * Continue path on page 3: the visitor edits their answers rather than
     * forking a second lead.
     */
    public static function replaceInquiryStudent(?UserContext $ctx, int $leadId, array $student): void {
        $lead = self::findLead($leadId);
        if (!$lead || (string)$lead['source'] !== 'inquiry') {
            throw new InvalidArgumentException('That is not an information-request lead.');
        }
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            // Only unconverted rows; a converted student is live data now.
            $pdo->prepare('DELETE FROM lead_students WHERE lead_id = ? AND converted_student_user_id IS NULL')
                ->execute([$leadId]);
            self::writeInquiryStudent($leadId, $student);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        self::log($ctx, 'lead.inquiry_student_saved', ['lead_id' => $leadId]);
    }

    private static function writeInquiryStudent(int $leadId, array $student): void {
        $first = trim((string)($student['first_name'] ?? ''));
        $last = trim((string)($student['last_name'] ?? ''));
        if ($first === '' || $last === '') {
            throw new InvalidArgumentException('Please give the student first and last name.');
        }
        $interests = array_values(array_intersect(
            (array)($student['instruments_of_interest'] ?? []),
            self::INQUIRY_INSTRUMENT_INTERESTS
        ));
        $age = (int)($student['age'] ?? 0);
        $enrollment = (string)($student['enrollment_status'] ?? '');

        self::pdo()->prepare(
            'INSERT INTO lead_students
               (lead_id, first_name, last_name, age, enrollment_status, instruments_of_interest, instruments_other)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([
            $leadId,
            $first,
            $last,
            $age > 0 ? $age : null,
            isset(self::ENROLLMENT_STATUSES[$enrollment]) ? $enrollment : null,
            json_encode($interests),
            self::orNull($student['instruments_other'] ?? null),
        ]);
    }

    /**
     * Page 4 of the information request: the family-level answers that are
     * asked once, whatever the student. Safe to call more than once — the
     * visitor can go back and resubmit.
     */
    public static function updateInquiryDetails(?UserContext $ctx, int $leadId, array $details): void {
        $lead = self::findLead($leadId);
        if (!$lead) {
            throw new NotFoundException('Lead not found.');
        }
        $owned = array_values(array_intersect(
            (array)($details['owned_instruments'] ?? []),
            self::OWNED_INSTRUMENT_CHOICES
        ));
        $theoryInterest = (string)($details['theory_program_interest'] ?? '');
        $theoryKnowledge = (string)($details['theory_knowledge'] ?? '');

        self::pdo()->prepare(
            'UPDATE leads SET
               semester_label = ?, owned_instruments = ?, owned_instruments_other = ?,
               music_background = ?, theory_program_interest = ?, theory_knowledge = ?,
               referral_source = ?, inquiry_comments = ?
             WHERE id = ?'
        )->execute([
            self::orNull($details['semester_label'] ?? null),
            json_encode($owned),
            self::orNull($details['owned_instruments_other'] ?? null),
            self::orNull($details['music_background'] ?? null),
            isset(self::THEORY_INTEREST_LABELS[$theoryInterest]) ? $theoryInterest : null,
            isset(self::THEORY_KNOWLEDGE_LABELS[$theoryKnowledge]) ? $theoryKnowledge : null,
            self::orNull($details['referral_source'] ?? null),
            self::orNull($details['comments'] ?? null),
            $leadId,
        ]);

        self::log($ctx, 'lead.inquiry_details_saved', ['lead_id' => $leadId]);
    }

    // ===== Convert (admin) =====

    // The default instruments-table match for a wizard choice. "Cello/Bass"
    // defaults to Cello; the convert form lets the admin pick Double Bass.
    public static function instrumentIdForChoice(string $choice): ?int {
        $choice = trim($choice);
        if ($choice === '') {
            return null; // An inquiry lead student has no instrument decided yet.
        }
        $name = $choice === 'Cello/Bass' ? 'Cello' : $choice;
        $row = InstrumentCatalog::findByName($name);
        return $row ? (int)$row['id'] : null;
    }

    // The instruments-table match for an information-request interest. The
    // inquiry vocabulary is the family's words; the catalog is ours.
    public static function instrumentIdForInterest(string $interest): ?int {
        $map = ['Bass' => 'Double Bass', 'Guitar Ensemble' => 'Guitar', 'Other' => ''];
        $name = $map[trim($interest)] ?? trim($interest);
        if ($name === '') {
            return null;
        }
        $row = InstrumentCatalog::findByName($name);
        return $row ? (int)$row['id'] : null;
    }

    /**
     * What the convert form should preselect for a lead student: the
     * registration wizard's single choice when there is one, otherwise the
     * first information-request interest that maps to a real instrument.
     */
    public static function defaultInstrumentIdForLeadStudent(array $leadStudent): ?int {
        $choice = (string)($leadStudent['instrument'] ?? '');
        // A returning bass player who keeps "Cello/Bass" is still on bass.
        if ($choice === 'Cello/Bass' && !empty($leadStudent['existing_student_user_id'])
            && in_array('Double Bass', InstrumentCatalog::namesForStudent((int)$leadStudent['existing_student_user_id']), true)) {
            $choice = 'Double Bass';
        }
        $chosen = self::instrumentIdForChoice($choice);
        if ($chosen) {
            return $chosen;
        }
        foreach (json_decode((string)($leadStudent['instruments_of_interest'] ?? '[]'), true) ?: [] as $interest) {
            $id = self::instrumentIdForInterest((string)$interest);
            if ($id) {
                return $id;
            }
        }
        return null;
    }

    /**
     * Turn a lead into live data: parent user (created or adopted by email),
     * child users with student profiles + instruments + parenthood links,
     * optional reservation placements, and the lead's Stripe payment moved
     * onto the ledger. A lead that has paid gets its slots CONFIRMED with the
     * semester charges posted and the payment set against them; an unpaid
     * lead's slots are pending_confirmation with no charges.
     *
     * $options:
     *   'students' => [lead_student_id => [
     *       'instrument_id' => int,          // admin's Cello/Bass resolution
     *       'date_of_birth' => ?string,
     *       'reservation' => ?['teacher_user_id','location_id','day_of_week','start_time','duration_minutes'],
     *   ]],
     *
     * Idempotent/safe to re-enter: already-converted lead students (their
     * converted_student_user_id is set) are skipped, the parent adoption is
     * an upsert, and the ledger payment insert is UNIQUE-guarded (plus a
     * cross-student session check so one session never credits two students).
     * Throws on reservation conflicts (nothing further is attempted; already
     * created people stay recorded on the lead so re-running just continues).
     */
    public static function convertLead(UserContext $ctx, int $leadId, array $options = []): array {
        self::assertAdmin($ctx);
        $lead = self::findLead($leadId);
        if (!$lead) {
            throw new NotFoundException('Lead not found.');
        }
        $leadStudents = self::studentsForLead($leadId);
        if (!$leadStudents) {
            throw new InvalidArgumentException('This lead has no students.');
        }
        $studentOptions = (array)($options['students'] ?? []);

        // 1. Parent: a re-registration names the account. Otherwise adopt by
        //    email or create, then fill in contact details non-destructively
        //    (only set what the lead knows).
        if (!empty($lead['reregistering_family_user_id'])) {
            $adopted = ['id' => (int)$lead['reregistering_family_user_id'], 'existed' => true];
        } else {
            $adopted = UserManagement::adoptOrCreatePerson($ctx, [
                'first_name' => (string)$lead['parent_first_name'],
                'last_name' => (string)$lead['parent_last_name'],
                'email' => (string)$lead['email'],
                'cell_phone' => (string)$lead['phone'],
            ]);
        }
        $parentUserId = (int)$adopted['id'];
        self::updateFamilyAccountFromLead($ctx, $lead, $parentUserId);

        // 2. Students.
        $studentUserIds = [];
        foreach ($leadStudents as $leadStudent) {
            $leadStudentId = (int)$leadStudent['id'];
            if (!empty($leadStudent['converted_student_user_id'])) {
                $studentUserIds[$leadStudentId] = (int)$leadStudent['converted_student_user_id'];
                continue;
            }
            $opts = (array)($studentOptions[$leadStudentId] ?? []);

            if (!empty($leadStudent['existing_student_user_id'])) {
                $studentUserId = (int)$leadStudent['existing_student_user_id'];
                self::updateExistingStudent($ctx, $studentUserId, $leadStudent, $opts);
                // Only a missing link: re-linking would blank the parent's role.
                if ($studentUserId !== $parentUserId
                    && !StudentTeacherManagement::isParentOf($parentUserId, $studentUserId)) {
                    StudentTeacherManagement::linkParentChild($ctx, $parentUserId, $studentUserId);
                }
                self::pdo()->prepare('UPDATE lead_students SET converted_student_user_id = ? WHERE id = ?')
                    ->execute([$studentUserId, $leadStudentId]);
                $studentUserIds[$leadStudentId] = $studentUserId;
                continue;
            }

            $studentUserId = UserManagement::createUser($ctx, [
                'first_name' => (string)$leadStudent['first_name'],
                'last_name' => (string)$leadStudent['last_name'],
                'email' => '',
                'no_login' => true,
            ]);
            // No birthday entered but the family gave a graduating class:
            // store a stand-in that puts the student in that class, flagged
            // approximate, so age-based views have something to work with.
            $dateOfBirth = trim((string)($opts['date_of_birth'] ?? '')) ?: null;
            $classOf = (int)($leadStudent['class_of'] ?? 0);
            $dobIsApproximate = false;
            if ($dateOfBirth === null && $classOf > 0) {
                $dateOfBirth = StudentTeacherManagement::approximateBirthdateForClassOf($classOf);
                $dobIsApproximate = true;
            }
            StudentTeacherManagement::ensureStudentProfile($ctx, $studentUserId, [
                'date_of_birth' => $dateOfBirth,
                'date_of_birth_is_approximate' => $dobIsApproximate,
                'class_of' => $leadStudent['class_of'] ?? null,
            ]);
            $instrumentId = (int)($opts['instrument_id'] ?? 0)
                ?: self::defaultInstrumentIdForLeadStudent($leadStudent);
            if ($instrumentId) {
                InstrumentCatalog::addStudentInstruments($ctx, $studentUserId, [$instrumentId]);
            }
            StudentTeacherManagement::linkParentChild($ctx, $parentUserId, $studentUserId);

            self::pdo()->prepare('UPDATE lead_students SET converted_student_user_id = ? WHERE id = ?')
                ->execute([$studentUserId, $leadStudentId]);
            $studentUserIds[$leadStudentId] = $studentUserId;
        }

        // 3. Optional reservation placements.
        //
        //    A family that PAID while registering (in full, or the first
        //    installment) has said yes with money: their slot is created
        //    CONFIRMED, the semester charges post, and step 4 sets the payment
        //    against them — so the student lands on the schedule with a zero
        //    balance, or with what is left to pay on the installment plan.
        //
        //    A family that has not paid starts as pending_confirmation (not
        //    pending_reach_out: they have already been in touch, so what is
        //    left is their yes to this slot) with no charges — those post
        //    when the reservation is later confirmed.
        require_once __DIR__ . '/ReservationManagement.php';
        require_once __DIR__ . '/Billing.php';
        $reservationIds = [];
        $semesterId = !empty($lead['semester_id']) ? (int)$lead['semester_id'] : null;
        $paidCents = (int)$lead['amount_paid_cents'];
        $confirmOnConvert = $paidCents > 0;
        $confirmedStudentIds = [];   // students given a confirmed slot here
        $chargedSemesterId = null;   // the term those charges (and the payment) belong to
        foreach ($leadStudents as $leadStudent) {
            $leadStudentId = (int)$leadStudent['id'];
            $reservation = $studentOptions[$leadStudentId]['reservation'] ?? null;
            if (!$reservation || empty($reservation['teacher_user_id'])) {
                continue;
            }
            // Fall through zero as well as missing: an inquiry lead student
            // has no lesson length at all, and a posted empty duration field
            // arrives as "0", which would book a zero-length lesson.
            $duration = (int)($reservation['duration_minutes'] ?? 0)
                ?: (int)($leadStudent['lesson_length_minutes'] ?? 0)
                ?: 30;
            $reservationSemesterId = (int)($reservation['semester_id'] ?? $semesterId);
            $slot = [
                'teacher_user_id' => (int)$reservation['teacher_user_id'],
                'location_id' => (int)($reservation['location_id'] ?? 0),
                'day_of_week' => (int)($reservation['day_of_week'] ?? -1),
                'start_time' => (string)($reservation['start_time'] ?? ''),
                'duration_minutes' => $duration,
            ];
            $includeInstallmentFee = !empty($lead['installment_plan']) && !$confirmedStudentIds;

            // A returning student may already hold a place this semester:
            // that reservation is moved to the slot and advanced, never
            // doubled. One staff have confirmed already is left as it is.
            require_once __DIR__ . '/ReregistrationManagement.php';
            $held = ReregistrationManagement::reservationHeldFor($leadStudent, $reservationSemesterId, $reservationIds);
            if ($held) {
                if ($held['status'] !== 'confirmed') {
                    ReservationManagement::updateReservation($ctx, (int)$held['id'], $slot);
                    ReservationManagement::setStatus(
                        $ctx, (int)$held['id'], $confirmOnConvert ? 'confirmed' : 'pending_confirmation',
                        ['include_installment_fee' => $includeInstallmentFee]
                    );
                }
                $reservationIds[] = (int)$held['id'];
                if ($confirmOnConvert) {
                    $confirmedStudentIds[] = $studentUserIds[$leadStudentId];
                    $chargedSemesterId = $chargedSemesterId ?? $reservationSemesterId;
                }
                continue;
            }
            $reservationIds[] = ReservationManagement::createReservation($ctx, $slot + [
                'semester_id' => $reservationSemesterId,
                'student_user_id' => $studentUserIds[$leadStudentId],
                'status' => $confirmOnConvert ? 'confirmed' : 'pending_confirmation',
            ], $confirmOnConvert
                ? [
                    'post_charges' => true,
                    // The installment fee is one per family: on the first
                    // student confirmed, when the family chose the plan.
                    'include_installment_fee' => $includeInstallmentFee,
                ]
                : ['post_charges' => false]);
            if ($confirmOnConvert) {
                $confirmedStudentIds[] = $studentUserIds[$leadStudentId];
                $chargedSemesterId = $chargedSemesterId ?? $reservationSemesterId;
            }
        }

        // 4. Move the Stripe payment onto the ledger. Skipped (with a notice)
        //    when it is already recorded anywhere, so one payment can never
        //    be credited twice.
        //
        //    First it is set against the charges just posted: each confirmed
        //    student is credited up to what they now owe. What is left over —
        //    the whole payment, when no slot was confirmed — is not parked on
        //    a child who may never use it:
        //      - a family with ONE child: it is that child's credit;
        //      - a family with more than one child: it becomes the PARENT's
        //        credit (Billing: parent credit), drawn on automatically
        //        whenever any of their children is charged.
        $paymentRecorded = false;
        $paymentNotice = null;
        $parentCreditCents = 0;
        // Whichever Stripe object the money came through — it doubles as the
        // ledger's idempotency key, so a payment can never be credited twice.
        $sessionId = self::paymentReference($lead);
        if ($paidCents > 0 && $sessionId !== '' && $studentUserIds) {
            if (Billing::stripeReferenceRecorded($sessionId)) {
                $paymentNotice = 'This payment is already on a ledger — not recorded again.';
            } else {
                $intentId = self::orNull($lead['stripe_payment_intent_id'] ?? null);
                $paymentSemesterId = $chargedSemesterId ?? $semesterId;
                $owed = [];
                // On the installment plan each child's share is their first
                // installment only (fees + half the tuition); the rest of
                // the payment is kept for the other children.
                foreach ($confirmedStudentIds as $studentId) {
                    $owed[$studentId] = Billing::balanceForStudentCents($studentId)
                        - Billing::installmentHoldbackCents($studentId, $paymentSemesterId, !empty($lead['installment_plan']));
                }
                $shares = Billing::allocatePaymentAcrossStudents($owed, $paidCents);
                $leftover = $paidCents - array_sum($shares);

                require_once __DIR__ . '/StudentTeacherManagement.php';
                $familyChildIds = array_map(
                    fn($child) => (int)$child['id'],
                    StudentTeacherManagement::childrenOfParent($parentUserId)
                );
                if ($leftover > 0 && count($familyChildIds) <= 1) {
                    // An only child: one ledger line carries share and leftover.
                    $onlyChildId = $familyChildIds[0] ?? (int)array_values($studentUserIds)[0];
                    $shares[$onlyChildId] = ($shares[$onlyChildId] ?? 0) + $leftover;
                    $leftover = 0;
                }
                foreach ($shares as $studentId => $cents) {
                    $paymentRecorded = Billing::recordStripePayment(
                        (int)$studentId, (int)$cents, $sessionId, $intentId, $paymentSemesterId
                    ) || $paymentRecorded;
                }
                if ($leftover > 0) {
                    $paymentRecorded = Billing::addParentCredit(
                        $ctx, $parentUserId, $leftover,
                        'Registration payment (Stripe) not yet used by any child\'s charges',
                        $paymentSemesterId, $sessionId, $intentId
                    ) || $paymentRecorded;
                    $parentCreditCents = $leftover;
                }
            }
        }

        // 5. Mark the lead converted.
        self::pdo()->prepare(
            "UPDATE leads SET status = 'converted', converted_parent_user_id = ?, converted_at = COALESCE(converted_at, NOW()) WHERE id = ?"
        )->execute([$parentUserId, $leadId]);

        self::log($ctx, 'lead.converted', [
            'lead_id' => $leadId,
            'parent_user_id' => $parentUserId,
            'student_user_ids' => array_values($studentUserIds),
            'reservation_ids' => $reservationIds,
            'payment_recorded' => $paymentRecorded,
        ]);

        return [
            'parent_user_id' => $parentUserId,
            'parent_existed' => (bool)$adopted['existed'],
            'student_user_ids' => $studentUserIds,
            'reservation_ids' => $reservationIds,
            // True when the slots were created confirmed (the family had
            // paid), false when they are pending confirmation.
            'reservations_confirmed' => $confirmOnConvert && (bool)$reservationIds,
            'payment_recorded' => $paymentRecorded,
            // Cents of the payment held as the parent's credit (a family with
            // more than one child, payment not yet used by charges).
            'parent_credit_cents' => $parentCreditCents,
            'payment_notice' => $paymentNotice,
        ];
    }

    /**
     * Put the contact details from a lead onto the parent's account. Blanks
     * never erase anything. A re-registration also carries the name and phone
     * the family has just checked; the email, being how they sign in, is only
     * changed from their profile.
     */
    public static function updateFamilyAccountFromLead(UserContext $ctx, array $lead, ?int $parentUserId = null): void {
        self::assertAdmin($ctx);
        $parentUserId = $parentUserId ?? (int)$lead['reregistering_family_user_id'];
        $columns = [
            'address_street_1' => 'address_street_1', 'address_street_2' => 'address_street_2',
            'address_city' => 'address_city', 'address_state' => 'address_state', 'address_zip' => 'address_zip',
        ];
        if (!empty($lead['reregistering_family_user_id'])) {
            $columns += ['parent_first_name' => 'first_name', 'parent_last_name' => 'last_name', 'phone' => 'cell_phone'];
        }
        $fields = [];
        foreach ($columns as $leadKey => $userKey) {
            if (trim((string)($lead[$leadKey] ?? '')) !== '') {
                $fields[$userKey] = (string)$lead[$leadKey];
            }
        }
        if ($fields) {
            UserManagement::updateProfile($ctx, $parentUserId, $fields);
        }
    }

    // Converting a re-registration: the student exists, so their record is
    // brought up to date with the form instead of a second one being made.
    private static function updateExistingStudent(UserContext $ctx, int $studentUserId, array $leadStudent, array $opts): void {
        UserManagement::updateProfile($ctx, $studentUserId, [
            'first_name' => (string)$leadStudent['first_name'],
            'last_name' => (string)$leadStudent['last_name'],
        ]);
        StudentTeacherManagement::ensureStudentProfile($ctx, $studentUserId, [
            'date_of_birth' => trim((string)($opts['date_of_birth'] ?? '')) ?: null,
            'class_of' => $leadStudent['class_of'] ?? null,
        ]);
        $instrumentId = (int)($opts['instrument_id'] ?? 0) ?: self::defaultInstrumentIdForLeadStudent($leadStudent);
        if ($instrumentId) {
            InstrumentCatalog::addStudentInstruments($ctx, $studentUserId, [$instrumentId]);
        }
    }

    // ===== Internals =====

    private static function assertAdmin(?UserContext $ctx): void {
        if (!$ctx || !$ctx->admin) {
            throw new ForbiddenException('Admins only');
        }
    }

    private static function orNull($v): ?string {
        if ($v === null) return null;
        $v = trim((string)$v);
        return $v === '' ? null : $v;
    }

    // "Class of" is optional, but a value that is given has to be a real
    // graduation year — a stray age or a mistyped digit is worth catching
    // while the family is still on the form.
    private static function normalizeClassOf($value): ?int {
        if ($value === null) {
            return null;
        }
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^\d{4}$/', $value) || (int)$value < 1900 || (int)$value > 2200) {
            throw new InvalidArgumentException(
                'Class of should be a four-digit graduation year, for example ' . (date('Y') + 6) . '.'
            );
        }
        return (int)$value;
    }

    private static function log(?UserContext $ctx, string $action, array $meta): void {
        try {
            ActivityLog::log($ctx, $action, $meta);
        } catch (\Throwable $e) {
            // Best-effort logging; never disrupt the main flow.
        }
    }

    // ── Checking and reviewing a conversion before it runs ────────────────

    /**
     * Are the slots picked for a conversion free? convertLead creates the
     * parent and the students first and only then books slots, so a clash
     * found there leaves half-made people behind; checking up front means a
     * bad pick costs nothing.
     *
     * $picks: [['semester_id','teacher_user_id','location_id','day_of_week',
     * 'start_time','duration_minutes'], ...]. Two siblings picking the same
     * slot would each look free on its own, so the picks are checked against
     * each other first, then against the schedule. Throws ConflictException.
     * A pick may carry 'held_reservation_id' (see withHeldReservations).
     */
    public static function assertPlacementsFree(array $picks): void {
        require_once __DIR__ . '/ScheduleConflicts.php';
        $seen = [];
        foreach ($picks as $pick) {
            $start = (int)round(strtotime('1970-01-01 ' . $pick['start_time']) / 60);
            $end = $start + (int)$pick['duration_minutes'];
            $key = $pick['teacher_user_id'] . ':' . $pick['day_of_week'];
            foreach ($seen[$key] ?? [] as [$otherStart, $otherEnd]) {
                if ($start < $otherEnd && $otherStart < $end) {
                    throw new ConflictException('Two of these students are booked into the same teacher at the same time.');
                }
            }
            $seen[$key][] = [$start, $end];

            $conflict = ScheduleConflicts::weeklySlotConflict(
                (int)$pick['semester_id'], (int)$pick['teacher_user_id'], (int)$pick['day_of_week'],
                (string)$pick['start_time'], (int)$pick['duration_minutes'],
                !empty($pick['held_reservation_id']) ? ['reservation_id' => (int)$pick['held_reservation_id']] : []
            );
            if ($conflict !== null) {
                throw new ConflictException($conflict);
            }
        }
    }

    /**
     * Mark each pick (keyed by lead student id) with the reservation a
     * returning student already holds that semester. Converting moves that
     * reservation, so it must not count as a clash with its own new slot.
     */
    public static function withHeldReservations(int $leadId, array $picks): array {
        require_once __DIR__ . '/ReregistrationManagement.php';
        $claimed = [];
        foreach (self::studentsForLead($leadId) as $leadStudent) {
            $id = (int)$leadStudent['id'];
            if (!isset($picks[$id])) {
                continue;
            }
            $held = ReregistrationManagement::reservationHeldFor($leadStudent, (int)$picks[$id]['semester_id'], $claimed);
            if ($held) {
                $claimed[] = (int)$held['id'];
                $picks[$id]['held_reservation_id'] = (int)$held['id'];
            }
        }
        return $picks;
    }

    /** The slots a set of convertLead $options would book, in assertPlacementsFree's shape. */
    public static function placementsInOptions(int $leadId, array $options): array {
        $lead = self::findLead($leadId);
        $leadSemesterId = $lead && !empty($lead['semester_id']) ? (int)$lead['semester_id'] : 0;
        $lengths = [];
        foreach (self::studentsForLead($leadId) as $leadStudent) {
            $lengths[(int)$leadStudent['id']] = (int)($leadStudent['lesson_length_minutes'] ?? 0);
        }
        $picks = [];
        foreach ((array)($options['students'] ?? []) as $leadStudentId => $entry) {
            $reservation = $entry['reservation'] ?? null;
            if (!$reservation || empty($reservation['teacher_user_id'])) {
                continue;
            }
            $picks[(int)$leadStudentId] = [
                'semester_id' => (int)($reservation['semester_id'] ?? $leadSemesterId),
                'teacher_user_id' => (int)$reservation['teacher_user_id'],
                'location_id' => (int)($reservation['location_id'] ?? 0),
                'day_of_week' => (int)($reservation['day_of_week'] ?? -1),
                'start_time' => (string)($reservation['start_time'] ?? ''),
                'duration_minutes' => (int)($reservation['duration_minutes'] ?? 0) ?: ($lengths[(int)$leadStudentId] ?? 0) ?: 30,
            ];
        }
        return self::withHeldReservations($leadId, $picks);
    }

    /**
     * What converting this lead with these $options (convertLead's) would
     * do, without doing it: whose account the parent becomes, which students
     * are created, which slots are booked and in what state, and, for a lead
     * that paid, the payment that moves onto the ledgers
     * ('payment_cents') with an ESTIMATE of the charges each confirmed slot
     * posts. The charges are estimated because the students do not exist
     * yet; the payment is exact.
     */
    public static function conversionReview(int $leadId, array $options = []): array {
        $lead = self::findLead($leadId);
        if (!$lead) {
            throw new NotFoundException('Lead not found.');
        }
        require_once __DIR__ . '/Billing.php';
        require_once __DIR__ . '/ReservationManagement.php';
        // A re-registration names the family's account and its students.
        $existingParent = !empty($lead['reregistering_family_user_id'])
            ? UserManagement::findById((int)$lead['reregistering_family_user_id'])
            : UserManagement::findByEmailAnyState((string)$lead['email']);
        $paidCents = (int)$lead['amount_paid_cents'];
        $picks = self::placementsInOptions($leadId, $options);
        $clash = null;
        try {
            self::assertPlacementsFree($picks);
        } catch (ConflictException $e) {
            $clash = $e->getMessage();
        }
        // As Billing does: an address that is known and not in the Bronx is the
        // non-resident rate; no address on file is the resident rate.
        $city = trim((string)($lead['address_city'] ?? ''));
        $zip = trim((string)($lead['address_zip'] ?? ''));
        $nonresident = !empty($lead['nonresident_pricing'])
            || (($city !== '' || $zip !== '') && !self::isBronxResident($city, $zip));
        $students = [];
        $estimatedCharges = 0;
        foreach (self::studentsForLead($leadId) as $leadStudent) {
            $leadStudentId = (int)$leadStudent['id'];
            $row = [
                'lead_student_id' => $leadStudentId,
                'name' => trim($leadStudent['first_name'] . ' ' . $leadStudent['last_name']),
                'already_converted_user_id' => !empty($leadStudent['converted_student_user_id']) ? (int)$leadStudent['converted_student_user_id'] : null,
                'updates_existing_user_id' => !empty($leadStudent['existing_student_user_id']) ? (int)$leadStudent['existing_student_user_id'] : null,
                'instrument_id' => (int)($options['students'][$leadStudentId]['instrument_id'] ?? 0)
                    ?: self::defaultInstrumentIdForLeadStudent($leadStudent),
                'reservation' => null,
            ];
            if (isset($picks[$leadStudentId])) {
                $pick = $picks[$leadStudentId];
                $row['reservation'] = $pick + ['status' => $paidCents > 0 ? 'confirmed' : 'pending_confirmation', 'estimated_charges' => []];
                $semester = SemesterManagement::find($pick['semester_id']);
                if ($paidCents > 0 && $semester) {
                    $st = self::pdo()->prepare('SELECT is_online FROM locations WHERE id = ?');
                    $st->execute([$pick['location_id']]);
                    $online = (int)$st->fetchColumn() === 1;
                    $rate = !SemesterManagement::hasNonresidentPricing($semester) ? 'resident' : ($online ? 'online' : ($nonresident ? 'nonresident' : 'resident'));
                    $lines = Billing::confirmationChargesEstimate($semester, $pick['duration_minutes'], $rate);
                    // One per family: the registration fee, and the installment
                    // plan fee when the family chose the plan.
                    if ($estimatedCharges > 0) {
                        $lines = array_values(array_filter($lines, fn(array $line): bool => $line['entry_type'] !== 'registration'));
                    } elseif (!empty($lead['installment_plan']) && SemesterManagement::installmentPlanFeeCents($semester) > 0) {
                        $lines[] = ['entry_type' => 'installment_plan_fee', 'description' => 'Installment plan fee',
                                    'amount_cents' => SemesterManagement::installmentPlanFeeCents($semester)];
                    }
                    $row['reservation']['estimated_charges'] = $lines;
                    $estimatedCharges += array_sum(array_column($lines, 'amount_cents'));
                }
            }
            $students[] = $row;
        }
        return [
            'lead_id' => $leadId,
            'status' => (string)$lead['status'],
            'parent' => [
                'name' => trim($lead['parent_first_name'] . ' ' . $lead['parent_last_name']),
                'email' => (string)$lead['email'],
                'adopts_existing_user_id' => $existingParent ? (int)$existingParent['id'] : null,
            ],
            'students' => $students,
            'slot_conflict' => $clash,
            'payment_cents' => $paidCents,
            'payment_already_on_a_ledger' => $paidCents > 0 && Billing::stripeReferenceRecorded(self::paymentReference($lead)),
            'installment_plan' => !empty($lead['installment_plan']),
            'estimated_charges_cents' => $estimatedCharges,
            'note' => $paidCents > 0
                ? 'This family paid when registering: each slot booked here is CONFIRMED, its charges post (the registration fee and the installment fee once per family), and the payment is set against them; what is left over stays as the only child\'s credit or becomes the parent\'s credit.'
                : 'Nothing was paid on this lead: slots are booked pending confirmation and nothing is charged.',
        ];
    }

    /**
     * convertLead for a caller that reviewed it first: the slots are checked
     * before anyone is created, and $expectedPaymentCents must be the
     * payment conversionReview() reported (0 for a lead that did not pay).
     */
    public static function convertLeadReviewed(UserContext $ctx, int $leadId, array $options, int $expectedPaymentCents): array {
        self::assertAdmin($ctx);
        $lead = self::findLead($leadId);
        if (!$lead) {
            throw new NotFoundException('Lead not found.');
        }
        require_once __DIR__ . '/Billing.php';
        Billing::assertExpectedTotal($expectedPaymentCents, (int)$lead['amount_paid_cents'], 'Converting this lead');
        self::assertPlacementsFree(self::placementsInOptions($leadId, $options));
        return self::convertLead($ctx, $leadId, $options);
    }
}
