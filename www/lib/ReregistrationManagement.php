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
require_once __DIR__ . '/ScheduleConflicts.php';
require_once __DIR__ . '/ReservationManagement.php';
require_once __DIR__ . '/LeadManagement.php';
require_once __DIR__ . '/Billing.php';

/**
 * Re-registration: a signed-in parent or student renews for the semester that
 * registration is open for. It is the public registration wizard (register/)
 * started with the family's own answers filled in, and it produces the same
 * lead — one that names the accounts it is about, so converting it updates
 * those people rather than creating them again.
 *
 * Kept exactly as they were and paid in full, the lessons are confirmed on
 * the spot (confirmPaidLead). Anything else is an ordinary lead for staff,
 * scheduled from the family's preferences.
 *
 * A "lesson" here is one reservation being renewed: the semester's own pending
 * reservation when staff have pre-populated it, otherwise the one the student
 * held in the family's most recent semester.
 */
class ReregistrationManagement {

    public const AVAILABILITY_CHANGED = 'Availability has changed, please change your input here.';

    /** Location answer when siblings have lessons in different places. */
    public const SAME_LOCATIONS = 'Same locations as now';

    private static function pdo(): PDO {
        return pdo();
    }

    // ===== Who and when =====

    /** The semester families can re-register for: registration is open and it has not ended. */
    public static function openSemester(?string $today = null): ?array {
        $semesterId = Settings::registrationSemesterId();
        $semester = $semesterId !== null ? SemesterManagement::find($semesterId) : null;
        return $semester && (string)$semester['end_date'] >= ($today ?? date('Y-m-d')) ? $semester : null;
    }

    /** The people this user may re-register: themself and their children. */
    private static function studentIdsForUser(int $userId): array {
        $children = array_map(fn($c) => (int)$c['id'], StudentTeacherManagement::childrenOfParent($userId));
        return array_values(array_unique(array_merge($children, [$userId])));
    }

    /**
     * The account whose contact details the registration carries: the signed-in
     * person, or a parent when a child with their own login is signed in.
     */
    public static function familyAccountFor(int $userId): ?array {
        if (!StudentTeacherManagement::childrenOfParent($userId)) {
            foreach (StudentTeacherManagement::parentsOfStudent($userId) as $parent) {
                $row = UserManagement::findById((int)$parent['id']);
                if ($row && empty($row['is_deleted'])) {
                    return $row;
                }
            }
        }
        return UserManagement::findById($userId);
    }

    // ===== The lessons being renewed =====

    /**
     * ['lessons' => [key => lesson], 'registered' => first names already done,
     *  'source_semester_id' => ?int]. Each lesson says whether its location
     * and its time are still available in the target semester.
     */
    public static function lessonsForUser(int $userId, int $targetSemesterId): array {
        $none = ['lessons' => [], 'registered' => [], 'source_semester_id' => null];
        $target = SemesterManagement::find($targetSemesterId);
        if (!$target) {
            return $none;
        }
        $ids = self::studentIdsForUser($userId);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $st = self::pdo()->prepare(
            "SELECT r.*, s.start_date AS semester_start_date,
                    su.first_name AS student_first_name, su.last_name AS student_last_name,
                    tu.first_name AS teacher_first_name, tu.last_name AS teacher_last_name,
                    tu.is_deleted AS teacher_is_deleted,
                    l.name AS location_name, l.is_online AS location_is_online, sp.class_of
             FROM semester_lesson_reservations r
             JOIN semesters s ON s.id = r.semester_id
             JOIN users su ON su.id = r.student_user_id
             JOIN users tu ON tu.id = r.teacher_user_id
             JOIN locations l ON l.id = r.location_id
             LEFT JOIN student_profiles sp ON sp.user_id = su.id
             WHERE r.student_user_id IN ($marks) AND su.is_deleted = 0
               AND ((r.semester_id = ? AND r.status <> 'deleted')
                 OR (s.start_date < ? AND r.semester_id <> ? AND r.status = 'confirmed'))
             ORDER BY s.start_date DESC, s.id DESC, su.first_name, su.id, r.day_of_week, r.start_time"
        );
        $st->execute(array_merge($ids, [$targetSemesterId, $target['start_date'], $targetSemesterId]));

        $current = [];
        $previous = [];
        $sourceSemesterId = null;
        $registered = [];
        foreach ($st->fetchAll() as $row) {
            $studentId = (int)$row['student_user_id'];
            if ((int)$row['semester_id'] === $targetSemesterId) {
                $current[$studentId][] = $row;
                if ($row['status'] === 'confirmed') {
                    $registered[$studentId] = (string)$row['student_first_name'];
                }
                continue;
            }
            $sourceSemesterId ??= (int)$row['semester_id'];
            if ((int)$row['semester_id'] === $sourceSemesterId) {
                $previous[$studentId][] = $row;
            }
        }
        $registered += self::studentsAlreadySubmitted($ids, $targetSemesterId);

        $activeLocationIds = array_map(
            fn($l) => (int)$l['id'], SemesterManagement::activeLocations($targetSemesterId)
        );
        $lessons = [];
        foreach (array_unique(array_merge(array_keys($current), array_keys($previous))) as $studentId) {
            if (isset($registered[$studentId])) {
                continue;
            }
            foreach (self::mergeLessons($current[$studentId] ?? [], $previous[$studentId] ?? []) as $row) {
                $lesson = self::lessonFromReservation($row, $targetSemesterId, $activeLocationIds, $sourceSemesterId);
                $lessons[$lesson['key']] = $lesson;
            }
        }
        return ['lessons' => $lessons, 'registered' => $registered, 'source_semester_id' => $sourceSemesterId];
    }

    /**
     * A student's pending reservations this semester, plus any lesson from
     * last semester that has no counterpart there (pre-populating skips a
     * lesson whose teacher or time is gone, and the family must hear of it).
     */
    private static function mergeLessons(array $current, array $previous): array {
        $unmatched = $current;
        $left = [];
        foreach ($previous as $row) {
            foreach ($unmatched as $i => $candidate) {
                if ($candidate['teacher_user_id'] === $row['teacher_user_id']
                    && $candidate['location_id'] === $row['location_id']) {
                    unset($unmatched[$i]);
                    continue 2;
                }
            }
            $left[] = $row;
        }
        // A reservation staff moved to another teacher or place still stands
        // for one of last semester's lessons.
        return array_merge($current, array_slice($left, count($unmatched)));
    }

    /** [student id => first name] for students on a paid or converted re-registration. */
    private static function studentsAlreadySubmitted(array $studentIds, int $semesterId): array {
        $marks = implode(',', array_fill(0, count($studentIds), '?'));
        $st = self::pdo()->prepare(
            "SELECT DISTINCT ls.existing_student_user_id AS id, u.first_name
             FROM lead_students ls
             JOIN leads l ON l.id = ls.lead_id
             JOIN users u ON u.id = ls.existing_student_user_id
             WHERE l.semester_id = ? AND l.reregistering_family_user_id IS NOT NULL
               AND l.status <> 'declined'
               AND (l.amount_paid_cents > 0 OR l.converted_at IS NOT NULL)
               AND ls.existing_student_user_id IN ($marks)"
        );
        $st->execute(array_merge([$semesterId], $studentIds));
        return array_column($st->fetchAll(), 'first_name', 'id');
    }

    private static function lessonFromReservation(array $r, int $semesterId, array $activeLocationIds, ?int $sourceSemesterId): array {
        $locationAvailable = in_array((int)$r['location_id'], $activeLocationIds, true);
        // With the location gone there is no slot to judge; ask only for a
        // new location rather than blanking the day and time as well.
        $timeAvailable = !$locationAvailable || (
            empty($r['teacher_is_deleted'])
            && self::slotProblem($r, $semesterId, (int)$r['semester_id'] === $semesterId ? (int)$r['id'] : null) === null
        );
        return [
            'key' => 'r' . (int)$r['id'],
            'reservation_id' => (int)$r['id'],
            'student_user_id' => (int)$r['student_user_id'],
            'first_name' => (string)$r['student_first_name'],
            'last_name' => (string)$r['student_last_name'],
            'class_of' => (string)($r['class_of'] ?? ''),
            'teacher_name' => trim($r['teacher_first_name'] . ' ' . $r['teacher_last_name']),
            'location_name' => (string)$r['location_name'],
            'is_online' => !empty($r['location_is_online']),
            'day_of_week' => (int)$r['day_of_week'],
            'start_time' => (string)$r['start_time'],
            'duration_minutes' => (int)$r['duration_minutes'],
            'instrument' => self::instrumentChoiceFor((int)$r['student_user_id'], (int)$r['teacher_user_id']),
            'guitar_ensemble' => $sourceSemesterId !== null
                && self::hadGuitarEnsemble((int)$r['student_user_id'], $sourceSemesterId) ? 1 : 0,
            'location_available' => $locationAvailable,
            'time_available' => $timeAvailable,
        ];
    }

    /** Why this teacher/place/time cannot be had in the semester, or null when it can. */
    private static function slotProblem(array $slot, int $semesterId, ?int $ownReservationId): ?string {
        if (!SemesterManagement::isTeacherAtLocation(
            $semesterId, (int)$slot['location_id'], (int)$slot['teacher_user_id'], (int)$slot['day_of_week']
        )) {
            return 'The teacher does not teach there on that day this semester.';
        }
        return ScheduleConflicts::weeklySlotConflict(
            $semesterId, (int)$slot['teacher_user_id'], (int)$slot['day_of_week'],
            (string)$slot['start_time'], (int)$slot['duration_minutes'],
            $ownReservationId !== null ? ['reservation_id' => $ownReservationId] : []
        );
    }

    /**
     * The wizard's instrument choice for this lesson. Reservations do not
     * record one, so it is only filled in when there is no doubt; '' leaves
     * the question for the family.
     */
    private static function instrumentChoiceFor(int $studentUserId, int $teacherUserId): string {
        $names = InstrumentCatalog::namesForStudent($studentUserId);
        if (count($names) > 1) {
            $names = array_values(array_intersect($names, InstrumentCatalog::namesForTeacher($teacherUserId)));
        }
        if (count($names) !== 1) {
            return '';
        }
        $choice = in_array($names[0], ['Cello', 'Double Bass'], true) ? 'Cello/Bass' : $names[0];
        return in_array($choice, LeadManagement::INSTRUMENT_CHOICES, true) ? $choice : '';
    }

    private static function hadGuitarEnsemble(int $studentUserId, int $semesterId): bool {
        $st = self::pdo()->prepare(
            'SELECT ls.guitar_ensemble FROM lead_students ls JOIN leads l ON l.id = ls.lead_id
             WHERE ls.converted_student_user_id = ? AND l.semester_id = ? ORDER BY ls.id DESC LIMIT 1'
        );
        $st->execute([$studentUserId, $semesterId]);
        return (int)$st->fetchColumn() === 1;
    }

    /** "Saturday at 4:00 PM" */
    public static function lessonTimeLabel(array $lesson): string {
        return ReservationManagement::DAY_LABELS[$lesson['day_of_week']] . ' at '
            . date('g:i A', strtotime('1970-01-01 ' . $lesson['start_time']));
    }

    // ===== Filling in the wizard =====

    /** The registration wizard's state, answered from what is on file. */
    public static function wizardState(int $userId, int $semesterId): array {
        $found = self::lessonsForUser($userId, $semesterId);
        $family = self::familyAccountFor($userId);
        if (!$found['lessons'] || !$family) {
            throw new InvalidArgumentException('There are no lessons to re-register for this semester.');
        }
        $lessons = $found['lessons'];
        $state = [
            'family' => [
                'first_name' => (string)$family['first_name'],
                'last_name' => (string)$family['last_name'],
                'phone' => (string)($family['cell_phone'] ?: $family['home_phone']),
                'email' => (string)($family['email'] ?? ''),
                'sms_consent' => self::lastSmsConsent((string)($family['email'] ?? '')),
                'address_street_1' => (string)($family['address_street_1'] ?? ''),
                'address_street_2' => (string)($family['address_street_2'] ?? ''),
                'address_city' => (string)($family['address_city'] ?? ''),
                'address_state' => (string)($family['address_state'] ?? ''),
                'address_zip' => (string)($family['address_zip'] ?? ''),
            ],
            'students' => array_values(array_map(fn(array $l) => [
                'first_name' => $l['first_name'],
                'last_name' => $l['last_name'],
                'class_of' => $l['class_of'],
                'instrument' => $l['instrument'],
                'lesson_length_minutes' => self::durationAvailable($l) ? $l['duration_minutes'] : 0,
                'guitar_ensemble' => $l['guitar_ensemble'],
                'lesson_key' => $l['key'],
            ], $lessons)),
            'scheduling' => self::schedulingAnswers($lessons),
            'policies_agreed' => false, // agreed afresh each semester
            'installment' => $found['source_semester_id'] === null ? null
                : (int)Billing::familyOnInstallmentPlan(
                    (int)reset($lessons)['student_user_id'], $found['source_semester_id']
                ),
            'max_step' => 0,
            'reregister' => [
                'user_id' => $userId,
                'family_user_id' => (int)$family['id'],
                'family_email' => (string)($family['email'] ?? ''),
                'semester_id' => $semesterId,
                'lessons' => $lessons,
            ],
        ];
        $openLeadId = self::unpaidLeadId((int)$family['id'], $semesterId, array_column($lessons, 'student_user_id'));
        if ($openLeadId !== null) {
            $state['lead_id'] = $openLeadId;
        }
        return $state;
    }

    private static function lastSmsConsent(string $email): int {
        $st = self::pdo()->prepare(
            "SELECT sms_consent FROM leads WHERE LOWER(email) = ? ORDER BY id DESC LIMIT 1"
        );
        $st->execute([strtolower(trim($email))]);
        return (int)$st->fetchColumn();
    }

    /**
     * A re-registration this family submitted and did not pay for, to be
     * rewritten rather than submitted twice. Only one about these students:
     * a child re-registering alone must not replace their parent's.
     */
    private static function unpaidLeadId(int $familyUserId, int $semesterId, array $studentIds): ?int {
        $st = self::pdo()->prepare(
            "SELECT id FROM leads WHERE reregistering_family_user_id = ? AND semester_id = ?
               AND amount_paid_cents = 0 AND status IN ('new','contacted','scheduled') ORDER BY id DESC"
        );
        $st->execute([$familyUserId, $semesterId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $leadId) {
            $lead = LeadManagement::findLead((int)$leadId);
            $on = array_filter(array_column(LeadManagement::studentsForLead((int)$leadId), 'existing_student_user_id'));
            if ($lead && LeadManagement::canFamilyStillEdit($lead)
                && !array_diff(array_map('intval', $on), array_map('intval', $studentIds))) {
                return (int)$leadId;
            }
        }
        return null;
    }

    public static function durationAvailable(array $lesson): bool {
        return in_array($lesson['duration_minutes'], LeadManagement::LESSON_LENGTHS, true);
    }

    /** Which scheduling questions these lessons can no longer answer. */
    public static function unavailable(array $lessons): array {
        return [
            'location' => in_array(false, array_column($lessons, 'location_available'), true),
            'time' => in_array(false, array_column($lessons, 'time_available'), true),
        ];
    }

    /** The scheduling answers that describe these lessons; blank where no longer available. */
    public static function schedulingAnswers(array $lessons): array {
        $locations = [];
        $days = [];
        $blocks = [];
        foreach ($lessons as $lesson) {
            $locations[] = $lesson['is_online']
                ? LeadManagement::ONLINE_LOCATION_PREFERENCE : $lesson['location_name'];
            if (!$lesson['is_online']) {
                $days[] = ReservationManagement::DAY_LABELS[$lesson['day_of_week']];
                $blocks[] = self::availabilityBlockFor($lesson['start_time']);
            }
        }
        $locations = array_values(array_unique($locations));
        $unavailable = self::unavailable($lessons);
        return [
            'location_preference' => $unavailable['location'] || !$locations ? ''
                : (count($locations) === 1 ? $locations[0] : self::SAME_LOCATIONS),
            'preferred_days' => $unavailable['time'] ? [] : array_values(array_unique($days)),
            'availability_blocks' => $unavailable['time'] ? [] : array_values(array_unique(array_filter($blocks))),
            'notes' => '',
        ];
    }

    /** '15:30:00' => '3-5'. Null for a lesson outside every block the form offers. */
    private static function availabilityBlockFor(string $startTime): ?string {
        $hour = (int)substr($startTime, 0, 2);
        $from = ['9-11' => 9, '11-1' => 11, '1-3' => 13, '3-5' => 15, '5-7' => 17];
        foreach ($from as $block => $start) {
            if ($hour >= $start && $hour < $start + 2) {
                return $block;
            }
        }
        return null;
    }

    /** The lessons still on the form, by the students' lesson keys. */
    public static function lessonsStillOnForm(array $reregister, array $students): array {
        return array_intersect_key(
            (array)$reregister['lessons'],
            array_flip(array_filter(array_column($students, 'lesson_key')))
        );
    }

    /**
     * What the family changed about their lessons, in words. Empty means every
     * lesson on the form is to stay exactly as it is. Leaving a student out is
     * not a change to the others. A note counts: someone has to read it.
     */
    public static function lessonChanges(array $reregister, array $students, array $scheduling): array {
        $changes = [];
        $lessons = self::lessonsStillOnForm($reregister, $students);
        foreach ($students as $student) {
            $name = (string)$student['first_name'];
            $lesson = $lessons[$student['lesson_key'] ?? ''] ?? null;
            if (!$lesson) {
                $changes[] = $name . ' was added';
                continue;
            }
            if ((int)$student['lesson_length_minutes'] !== $lesson['duration_minutes']) {
                $changes[] = 'the lesson length for ' . $name;
            }
            if ($lesson['instrument'] !== '' && $student['instrument'] !== $lesson['instrument']) {
                $changes[] = 'the instrument for ' . $name;
            }
            if ((int)!empty($student['guitar_ensemble']) !== $lesson['guitar_ensemble']) {
                $changes[] = 'Guitar Ensemble for ' . $name;
            }
        }
        $was = self::schedulingAnswers($lessons);
        $unavailable = self::unavailable($lessons);
        $sorted = function (array $values): array {
            sort($values);
            return $values;
        };
        if ($unavailable['location'] || (string)$scheduling['location_preference'] !== $was['location_preference']) {
            $changes[] = 'the location';
        }
        if ($unavailable['time']
            || $sorted((array)$scheduling['preferred_days']) !== $sorted($was['preferred_days'])
            || $sorted((array)$scheduling['availability_blocks']) !== $sorted($was['availability_blocks'])) {
            $changes[] = 'the day or time';
        }
        if (trim((string)($scheduling['notes'] ?? '')) !== '') {
            $changes[] = 'a note for our staff was added';
        }
        return $changes;
    }

    /**
     * The students as createLead() wants them, each tied to the account they
     * are. An "added" student who is already one of the family's children is
     * that child, not a new person.
     */
    public static function leadStudents(array $reregister, array $students): array {
        $lessons = self::lessonsStillOnForm($reregister, $students);
        $known = [];
        foreach (array_unique([(int)$reregister['user_id'], (int)$reregister['family_user_id']]) as $id) {
            foreach (self::studentIdsForUser($id) as $personId) {
                $person = UserManagement::findById($personId);
                if ($person && empty($person['is_deleted'])) {
                    $known[self::nameKey($person)] = $personId;
                }
            }
        }
        foreach ($students as &$student) {
            $lesson = $lessons[$student['lesson_key'] ?? ''] ?? null;
            $student['existing_student_user_id'] = $lesson['student_user_id'] ?? $known[self::nameKey($student)] ?? null;
            $student['renewed_reservation_id'] = $lesson['reservation_id'] ?? null;
        }
        return $students;
    }

    private static function nameKey(array $person): string {
        return mb_strtolower(trim((string)$person['first_name']) . '|' . trim((string)$person['last_name']));
    }

    // ===== Turning the lead into confirmed lessons =====

    /**
     * The reservation in this semester that a lead student is renewing: the
     * one they renewed directly, or one staff have pre-populated since. Null
     * when there is none yet. $claimed: ids already used by this lead.
     */
    public static function reservationHeldFor(array $leadStudent, int $semesterId, array $claimed = []): ?array {
        $studentUserId = (int)($leadStudent['existing_student_user_id'] ?? 0);
        $renewedId = (int)($leadStudent['renewed_reservation_id'] ?? 0);
        if (!$studentUserId || !$renewedId) {
            return null;
        }
        $candidates = array_values(array_filter(
            ReservationManagement::reservationsForStudent($studentUserId, $semesterId),
            fn(array $r) => !in_array((int)$r['id'], $claimed, true)
        ));
        $renewed = ReservationManagement::findReservation($renewedId);
        foreach ($candidates as $r) {
            if ((int)$r['id'] === $renewedId) {
                return $r;
            }
        }
        foreach ($candidates as $r) {
            if ($renewed && (int)$r['teacher_user_id'] === (int)$renewed['teacher_user_id']
                && (int)$r['location_id'] === (int)$renewed['location_id']) {
                return $r;
            }
        }
        return count($candidates) === 1 ? $candidates[0] : null;
    }

    /**
     * The slot a lead student asked to keep, as a convertLead() reservation
     * option: the held reservation's, else the one from last semester. Null
     * when the family changed something or there is nothing to keep.
     */
    public static function keptSlotFor(array $lead, array $leadStudent, int $semesterId, array $claimed = []): ?array {
        if (empty($lead['keeps_current_lessons']) || empty($leadStudent['renewed_reservation_id'])) {
            return null;
        }
        $slot = self::reservationHeldFor($leadStudent, $semesterId, $claimed)
            ?? ReservationManagement::findReservation((int)$leadStudent['renewed_reservation_id']);
        return !$slot || $slot['status'] === 'deleted' ? null : [
            'reservation_id' => (int)$slot['semester_id'] === $semesterId ? (int)$slot['id'] : null,
            'semester_id' => $semesterId,
            'teacher_user_id' => (int)$slot['teacher_user_id'],
            'location_id' => (int)$slot['location_id'],
            'day_of_week' => (int)$slot['day_of_week'],
            'start_time' => substr((string)$slot['start_time'], 0, 5),
            'duration_minutes' => (int)$slot['duration_minutes'],
        ];
    }

    /**
     * Called once a lead's payment is recorded. An unchanged re-registration
     * paid in full is converted here and now, which confirms its lessons and
     * posts the charges with the payment against them. If anything stands in
     * the way the payment stays safely on the lead, with a note telling staff
     * why. Returns whether the lessons were confirmed.
     */
    public static function confirmPaidLead(int $leadId): bool {
        $lead = LeadManagement::findLead($leadId);
        if (!$lead || empty($lead['reregistering_family_user_id']) || empty($lead['keeps_current_lessons'])
            || !empty($lead['installment_plan']) || !empty($lead['converted_at'])
            || (int)$lead['amount_paid_cents'] <= 0
            || (int)$lead['amount_paid_cents'] < (int)$lead['amount_quoted_cents']) {
            return false;
        }
        // The family's own yes, carried out by the system: converting needs
        // admin rights, and the log should still name who caused it. This
        // context never leaves this method.
        $ctx = new UserContext((int)$lead['reregistering_family_user_id'], true);
        $semesterId = (int)$lead['semester_id'];
        try {
            // Residency decides the rate charged, so the address given on the
            // form has to be on the account before that is checked.
            LeadManagement::updateFamilyAccountFromLead($ctx, $lead);
            $semester = SemesterManagement::find($semesterId);
            $options = ['students' => []];
            $claimed = [];
            foreach (LeadManagement::studentsForLead($leadId) as $student) {
                $slot = self::keptSlotFor($lead, $student, $semesterId, $claimed);
                if (!$slot) {
                    throw new RuntimeException('The lesson for ' . $student['first_name'] . ' is no longer on the schedule.');
                }
                if ($slot['duration_minutes'] !== (int)$student['lesson_length_minutes']) {
                    throw new RuntimeException('The lesson length for ' . $student['first_name'] . ' has changed since they registered.');
                }
                if ($slot['reservation_id'] !== null) {
                    $claimed[] = $slot['reservation_id'];
                }
                if (($problem = self::slotProblem($slot, $semesterId, $slot['reservation_id'])) !== null) {
                    throw new RuntimeException($problem);
                }
                $rate = Billing::lessonRateFor($semester, (int)$student['existing_student_user_id'], $slot['location_id']);
                if (($rate !== 'resident') !== !empty($lead['nonresident_pricing'])
                    && SemesterManagement::hasNonresidentPricing($semester)) {
                    throw new RuntimeException('The tuition rate on the account for ' . $student['first_name']
                        . ' differs from the rate the family was quoted.');
                }
                $options['students'][(int)$student['id']] = ['reservation' => $slot];
            }
            LeadManagement::convertLead($ctx, $leadId, $options);
            return true;
        } catch (\Throwable $e) {
            LeadManagement::addSystemNote($leadId,
                'Paid in full and nothing changed, but the lessons could not be confirmed automatically: '
                . $e->getMessage() . ' Please convert this lead to confirm them.');
            return false;
        }
    }
}
