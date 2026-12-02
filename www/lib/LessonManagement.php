<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/ScheduleConflicts.php';

// Lesson occurrences. Lessons are only ever created by
// ReservationManagement::generateLessonsForReservation; this class reads
// them and manages per-occurrence facts: moving one week, attendance
// ("missed" = attended 0), substitutes, location overrides, and cancellation.
//
// The "effective teacher" of a lesson is the substitute when one is set,
// otherwise the reservation's teacher. The "effective location" is the
// override when set, otherwise the reservation's location.
class LessonManagement {

    private static function pdo(): PDO {
        return pdo();
    }

    /**
     * The SELECT every lesson query shares: lesson + reservation + names.
     *
     * A one-off lesson has no reservation, so the semester, teacher, student
     * and location it would have inherited are read off the lesson itself.
     * The reservation still wins where there is one, which keeps every
     * existing row behaving exactly as before. `is_ad_hoc` lets callers tell
     * the two apart without knowing how it is stored.
     *
     * `room` is the standing teacher's room at the lesson's location on that
     * weekday (their meeting link when the location `is_online`); null when
     * the lesson was moved somewhere they have no assignment.
     */
    private const LESSON_SELECT = "
        SELECT l.*,
               COALESCE(r.semester_id, l.semester_id) AS semester_id,
               COALESCE(r.teacher_user_id, l.teacher_user_id) AS teacher_user_id,
               COALESCE(r.location_id, l.location_id) AS location_id,
               COALESCE(r.student_user_id, l.student_user_id) AS student_user_id,
               r.day_of_week, r.status AS reservation_status,
               r.start_time AS reservation_start_time,
               r.duration_minutes AS reservation_duration_minutes,
               (l.semester_lesson_reservation_id IS NULL) AS is_ad_hoc,
               COALESCE(l.substitute_teacher_user_id, r.teacher_user_id, l.teacher_user_id) AS effective_teacher_user_id,
               COALESCE(l.location_id_override, r.location_id, l.location_id) AS effective_location_id,
               su.first_name AS student_first_name, su.last_name AS student_last_name,
               su.preferred_name AS student_preferred_name,
               tu.first_name AS teacher_first_name, tu.last_name AS teacher_last_name,
               stu.first_name AS substitute_first_name, stu.last_name AS substitute_last_name,
               loc.name AS location_name, loc.is_online AS is_online,
               slt.room AS room
        FROM lessons l
        LEFT JOIN semester_lesson_reservations r ON r.id = l.semester_lesson_reservation_id
        JOIN users su ON su.id = COALESCE(r.student_user_id, l.student_user_id)
        JOIN users tu ON tu.id = COALESCE(r.teacher_user_id, l.teacher_user_id)
        LEFT JOIN users stu ON stu.id = l.substitute_teacher_user_id
        JOIN locations loc ON loc.id = COALESCE(l.location_id_override, r.location_id, l.location_id)
        LEFT JOIN semester_location_teachers slt
               ON slt.semester_id = COALESCE(r.semester_id, l.semester_id)
              AND slt.location_id = loc.id
              AND slt.teacher_user_id = COALESCE(r.teacher_user_id, l.teacher_user_id)
              AND slt.day_of_week = DAYOFWEEK(l.start_datetime) - 1
    ";

    // Filters cannot use the SELECT's aliases (MySQL resolves WHERE before
    // them), so the same COALESCEs are named here and reused verbatim.
    private const F_TEACHER = 'COALESCE(l.substitute_teacher_user_id, r.teacher_user_id, l.teacher_user_id)';
    private const F_SEMESTER = 'COALESCE(r.semester_id, l.semester_id)';
    private const F_STUDENT = 'COALESCE(r.student_user_id, l.student_user_id)';

    // ── Queries ────────────────────────────────────────────────────────────

    public static function getLesson(int $lessonId): ?array {
        $st = self::pdo()->prepare(self::LESSON_SELECT . ' WHERE l.id=? LIMIT 1');
        $st->execute([$lessonId]);
        $row = $st->fetch();
        return $row ?: null;
    }

    /**
     * A teacher's lessons on one date (as effective teacher), time order.
     *
     * Cancelled lessons are included by default because the teacher still
     * wants to see that the lesson was called off. Anything asking "is this
     * teacher free?" must pass false — a cancelled lesson holds nothing.
     */
    public static function lessonsForTeacherOnDate(int $teacherUserId, string $date, bool $includeCancelled = true): array {
        $st = self::pdo()->prepare(
            self::LESSON_SELECT .
            ' WHERE DATE(l.start_datetime) = ?
                AND ' . self::F_TEACHER . ' = ?'
            . ($includeCancelled ? '' : ' AND l.cancelled_at IS NULL') .
            ' ORDER BY l.start_datetime'
        );
        $st->execute([$date, $teacherUserId]);
        return $st->fetchAll();
    }

    /** The teacher's next date with lessons strictly after $afterDate, or null. */
    public static function nextTeachingDateForTeacher(int $teacherUserId, string $afterDate): ?string {
        $st = self::pdo()->prepare(
            'SELECT DATE(l.start_datetime) AS d
             FROM lessons l
             LEFT JOIN semester_lesson_reservations r ON r.id = l.semester_lesson_reservation_id
             WHERE DATE(l.start_datetime) > ?
               AND ' . self::F_TEACHER . ' = ?
             ORDER BY l.start_datetime LIMIT 1'
        );
        $st->execute([$afterDate, $teacherUserId]);
        $d = $st->fetchColumn();
        return $d !== false ? (string)$d : null;
    }

    /**
     * The teacher's teaching days from $fromDate on: one row per date with
     * the lessons on it counted, when the day starts and ends, and where it
     * is spent. Lessons here are sparse and spread across buildings, so what
     * a teacher wants first is which days they work and where — the hour by
     * hour comes after they pick one.
     *
     * Cancelled lessons are left out: a day whose lessons were all called off
     * is not a day they have to be anywhere.
     *
     * Rows: lesson_date, lesson_count, first_start, last_end, location_names.
     */
    public static function upcomingTeachingDaysForTeacher(int $teacherUserId, string $fromDate, int $limit = 20): array {
        $limit = max(1, min(200, $limit));
        $st = self::pdo()->prepare(
            'SELECT DATE(l.start_datetime) AS lesson_date,
                    COUNT(*) AS lesson_count,
                    MIN(l.start_datetime) AS first_start,
                    MAX(l.start_datetime + INTERVAL l.duration_minutes MINUTE) AS last_end,
                    GROUP_CONCAT(DISTINCT loc.name ORDER BY loc.name SEPARATOR ", ") AS location_names
             FROM lessons l
             LEFT JOIN semester_lesson_reservations r ON r.id = l.semester_lesson_reservation_id
             JOIN locations loc ON loc.id = COALESCE(l.location_id_override, r.location_id, l.location_id)
             WHERE DATE(l.start_datetime) >= ?
               AND ' . self::F_TEACHER . ' = ?
               AND l.cancelled_at IS NULL
             GROUP BY lesson_date
             ORDER BY lesson_date
             LIMIT ' . $limit
        );
        $st->execute([$fromDate, $teacherUserId]);
        return $st->fetchAll();
    }

    /** The teacher's previous date with lessons strictly before $beforeDate, or null. */
    public static function previousTeachingDateForTeacher(int $teacherUserId, string $beforeDate): ?string {
        $st = self::pdo()->prepare(
            'SELECT DATE(l.start_datetime) AS d
             FROM lessons l
             LEFT JOIN semester_lesson_reservations r ON r.id = l.semester_lesson_reservation_id
             WHERE DATE(l.start_datetime) < ?
               AND ' . self::F_TEACHER . ' = ?
             ORDER BY l.start_datetime DESC LIMIT 1'
        );
        $st->execute([$beforeDate, $teacherUserId]);
        $d = $st->fetchColumn();
        return $d !== false ? (string)$d : null;
    }

    /**
     * Lessons in a date range (inclusive), optionally one semester — calendars.
     * Pass false for $includeCancelled to leave out lessons that were called
     * off, which is what the admin calendar wants: the slot is free again and
     * showing it would suggest otherwise.
     */
    public static function lessonsBetween(string $fromDate, string $toDate, ?int $semesterId = null, bool $includeCancelled = true): array {
        $sql = self::LESSON_SELECT . ' WHERE DATE(l.start_datetime) BETWEEN ? AND ?';
        $params = [$fromDate, $toDate];
        if ($semesterId !== null) {
            $sql .= ' AND ' . self::F_SEMESTER . ' = ?';
            $params[] = $semesterId;
        }
        if (!$includeCancelled) {
            $sql .= ' AND l.cancelled_at IS NULL';
        }
        $st = self::pdo()->prepare($sql . ' ORDER BY l.start_datetime');
        $st->execute($params);
        return $st->fetchAll();
    }

    /** Lessons in a date range for one teacher (as effective teacher). */
    public static function lessonsBetweenForTeacher(int $teacherUserId, string $fromDate, string $toDate): array {
        $st = self::pdo()->prepare(
            self::LESSON_SELECT .
            ' WHERE DATE(l.start_datetime) BETWEEN ? AND ?
                AND ' . self::F_TEACHER . ' = ?
              ORDER BY l.start_datetime'
        );
        $st->execute([$fromDate, $toDate, $teacherUserId]);
        return $st->fetchAll();
    }

    /** Every lesson a teacher teaches across these semesters (as effective teacher). */
    public static function lessonsForTeacherInSemesters(int $teacherUserId, array $semesterIds): array {
        $semesterIds = array_values(array_unique(array_map('intval', $semesterIds)));
        if (!$semesterIds) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($semesterIds), '?'));
        $st = self::pdo()->prepare(
            self::LESSON_SELECT .
            ' WHERE ' . self::F_SEMESTER . " IN ($placeholders)
                AND " . self::F_TEACHER . " = ?
              ORDER BY l.start_datetime"
        );
        $st->execute(array_merge($semesterIds, [$teacherUserId]));
        return $st->fetchAll();
    }

    /** Every lesson a set of students has across these semesters. */
    public static function lessonsForStudentsInSemesters(array $studentUserIds, array $semesterIds): array {
        $ids = array_values(array_unique(array_map('intval', $studentUserIds)));
        $semesterIds = array_values(array_unique(array_map('intval', $semesterIds)));
        if (!$ids || !$semesterIds) {
            return [];
        }
        $studentPlaceholders = implode(',', array_fill(0, count($ids), '?'));
        $semesterPlaceholders = implode(',', array_fill(0, count($semesterIds), '?'));
        $st = self::pdo()->prepare(
            self::LESSON_SELECT .
            ' WHERE ' . self::F_SEMESTER . " IN ($semesterPlaceholders) AND " . self::F_STUDENT . " IN ($studentPlaceholders)
              ORDER BY l.start_datetime"
        );
        $st->execute(array_merge($semesterIds, $ids));
        return $st->fetchAll();
    }

    /** Lessons in a date range for a set of students (parent/student calendars). */
    public static function lessonsBetweenForStudents(array $studentUserIds, string $fromDate, string $toDate): array {
        $ids = array_values(array_map('intval', $studentUserIds));
        if (!$ids) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $st = self::pdo()->prepare(
            self::LESSON_SELECT .
            " WHERE DATE(l.start_datetime) BETWEEN ? AND ? AND " . self::F_STUDENT . " IN ($placeholders)
              ORDER BY l.start_datetime"
        );
        $st->execute(array_merge([$fromDate, $toDate], $ids));
        return $st->fetchAll();
    }

    /** A student's upcoming lessons from $fromDate on, soonest first. */
    public static function upcomingLessonsForStudent(int $studentUserId, string $fromDate, int $limit = 20): array {
        $limit = max(1, min(100, $limit));
        $st = self::pdo()->prepare(
            self::LESSON_SELECT .
            ' WHERE ' . self::F_STUDENT . " = ? AND DATE(l.start_datetime) >= ?
              ORDER BY l.start_datetime LIMIT $limit"
        );
        $st->execute([$studentUserId, $fromDate]);
        return $st->fetchAll();
    }

    /**
     * A student's lessons that have already happened, most recent first —
     * where the notes and materials from them are, which is what a family
     * looks back for.
     */
    public static function recentLessonsForStudent(int $studentUserId, string $beforeDate, int $limit = 4): array {
        $limit = max(1, min(100, $limit));
        $st = self::pdo()->prepare(
            self::LESSON_SELECT .
            ' WHERE ' . self::F_STUDENT . " = ? AND DATE(l.start_datetime) < ?
              ORDER BY l.start_datetime DESC LIMIT $limit"
        );
        $st->execute([$studentUserId, $beforeDate]);
        return $st->fetchAll();
    }

    /**
     * The next lessons across a set of students, soonest first — a family's
     * whole week in one list. Cancelled lessons are kept (the parent still
     * wants to see the week was called off), as in the per-student view.
     */
    public static function upcomingLessonsForStudents(array $studentUserIds, string $fromDate, int $limit = 4): array {
        $ids = array_values(array_map('intval', $studentUserIds));
        if (!$ids) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $st = self::pdo()->prepare(
            self::LESSON_SELECT .
            ' WHERE ' . self::F_STUDENT . " IN ($placeholders) AND DATE(l.start_datetime) >= ?
              ORDER BY l.start_datetime LIMIT $limit"
        );
        $st->execute(array_merge($ids, [$fromDate]));
        return $st->fetchAll();
    }

    /** The student ids a lesson involves (the reservation's student). */
    public static function lessonStudentIds(int $lessonId): array {
        $lesson = self::getLesson($lessonId);
        return $lesson ? [(int)$lesson['student_user_id']] : [];
    }

    // ── Mutations ──────────────────────────────────────────────────────────

    /**
     * Book a single lesson straight onto the calendar, with no standing weekly
     * reservation behind it — the one-off make-up or trial that does not
     * belong to a pattern.
     *
     * It carries no charge. Money follows a confirmed reservation, and there
     * is deliberately no reservation here.
     *
     * $fields: semester_id, teacher_user_id, student_user_id, location_id,
     * start_datetime, duration_minutes, and why it is being added:
     * adhoc_reason (one of ADHOC_REASONS; the admin screens always give one)
     * and an optional adhoc_note. Returns the new lesson id.
     */
    public static function createAdHocLesson(?UserContext $ctx, array $fields): int {
        self::assertAdmin($ctx);

        $semesterId = (int)($fields['semester_id'] ?? 0);
        $teacherUserId = (int)($fields['teacher_user_id'] ?? 0);
        $studentUserId = (int)($fields['student_user_id'] ?? 0);
        $locationId = (int)($fields['location_id'] ?? 0);
        $duration = (int)($fields['duration_minutes'] ?? 30);

        $start = strtotime((string)($fields['start_datetime'] ?? ''));
        if ($start === false) {
            throw new InvalidArgumentException('That is not a time we understand.');
        }
        $startDatetime = date('Y-m-d H:i:s', $start);

        if ($semesterId <= 0 || $locationId <= 0) {
            throw new InvalidArgumentException('A one-off lesson needs a semester and a location.');
        }
        if ($studentUserId <= 0) {
            throw new InvalidArgumentException('Please pick a student.');
        }
        if ($duration <= 0 || $duration > 240) {
            throw new InvalidArgumentException('Lesson length looks wrong.');
        }
        $st = self::pdo()->prepare('SELECT 1 FROM teacher_profiles WHERE user_id=?');
        $st->execute([$teacherUserId]);
        if (!$st->fetchColumn()) {
            throw new InvalidArgumentException('That is not a teacher.');
        }

        $reason = trim((string)($fields['adhoc_reason'] ?? ''));
        if ($reason !== '' && !isset(self::ADHOC_REASONS[$reason])) {
            throw new InvalidArgumentException('Please say why this lesson is being added.');
        }
        $note = trim((string)($fields['adhoc_note'] ?? ''));
        if (mb_strlen($note) > 500) {
            throw new InvalidArgumentException('That note is too long (500 characters at most).');
        }

        // The teacher has to actually be free — a one-off is a real commitment.
        $conflict = ScheduleConflicts::occurrenceConflict($teacherUserId, $startDatetime, $duration);
        if ($conflict !== null) {
            throw new ConflictException($conflict);
        }

        // lesson_number 0: this is not the Nth of anything.
        self::pdo()->prepare(
            'INSERT INTO lessons
               (semester_lesson_reservation_id, semester_id, teacher_user_id, student_user_id, location_id,
                start_datetime, duration_minutes, lesson_number, adhoc_reason, adhoc_note, created_by_user_id)
             VALUES (NULL,?,?,?,?,?,?,0,?,?,?)'
        )->execute([
            $semesterId, $teacherUserId, $studentUserId, $locationId,
            $startDatetime, $duration,
            $reason !== '' ? $reason : null, $note !== '' ? $note : null, $ctx->id,
        ]);
        $lessonId = (int)self::pdo()->lastInsertId();

        self::log($ctx, 'lesson.ad_hoc_created', [
            'lesson_id' => $lessonId, 'semester_id' => $semesterId,
            'teacher_user_id' => $teacherUserId, 'student_user_id' => $studentUserId,
            'start_datetime' => $startDatetime,
        ]);
        return $lessonId;
    }

    /** Was this lesson booked on its own, with no standing reservation? */
    public static function isAdHoc(array $lesson): bool {
        return empty($lesson['semester_lesson_reservation_id']);
    }

    /**
     * Remove a one-off lesson outright. A lesson that belongs to a reservation
     * is never deleted here — cancel it instead, so the family keeps the record
     * of a lesson that was promised.
     */
    public static function deleteAdHocLesson(?UserContext $ctx, int $lessonId): void {
        self::assertAdmin($ctx);
        $lesson = self::requireLesson($lessonId);
        if (!self::isAdHoc($lesson)) {
            throw new InvalidArgumentException('This lesson belongs to a weekly booking — cancel it instead.');
        }
        self::pdo()->prepare('DELETE FROM lessons WHERE id=?')->execute([$lessonId]);
        self::log($ctx, 'lesson.ad_hoc_deleted', ['lesson_id' => $lessonId]);
    }

    /**
     * Move one lesson to another moment, and/or hand it to another teacher.
     *
     * This is the calendar's drag-and-drop, so a single gesture can change the
     * date, the time, the teacher and the location at once. The teacher is
     * expressed the way this app already expresses "someone else is covering
     * this week": as a substitute on the occurrence, never by touching the
     * standing reservation. Dropping a lesson back on its own teacher's column
     * clears the substitute again, which is the only way to undo it by drag.
     *
     * $teacherUserId and $locationId are the column dropped on; pass null to
     * leave either as it is. Throws if the moment is not free for whoever ends
     * up teaching it, so nothing commits on a clash.
     */
    public static function moveLesson(
        ?UserContext $ctx,
        int $lessonId,
        string $newStartDatetime,
        ?int $teacherUserId = null,
        ?int $locationId = null
    ): void {
        self::assertAdmin($ctx);
        $lesson = self::requireLesson($lessonId);
        if (!empty($lesson['cancelled_at'])) {
            throw new InvalidArgumentException('This lesson was cancelled.');
        }

        $start = strtotime($newStartDatetime);
        if ($start === false) {
            throw new InvalidArgumentException('That is not a time we understand.');
        }
        $newStart = date('Y-m-d H:i:s', $start);

        // Who teaches it after the move, and therefore whose diary has to be
        // free: the substitute when one is being set, otherwise the
        // reservation's own teacher.
        $ownTeacherId = (int)$lesson['teacher_user_id'];
        $newTeacherId = $teacherUserId ?? (int)$lesson['effective_teacher_user_id'];
        $adHoc = self::isAdHoc($lesson);
        // A one-off has no standing teacher to substitute FOR, so dropping it
        // on another column simply changes whose lesson it is.
        $substituteId = ($adHoc || $newTeacherId === $ownTeacherId) ? null : $newTeacherId;

        if ($newTeacherId !== $ownTeacherId) {
            $st = self::pdo()->prepare('SELECT 1 FROM teacher_profiles WHERE user_id=?');
            $st->execute([$newTeacherId]);
            if (!$st->fetchColumn()) {
                throw new InvalidArgumentException(
                    $adHoc ? 'That is not a teacher.' : 'The substitute must be a teacher.'
                );
            }
        }

        $conflict = ScheduleConflicts::occurrenceConflict(
            $newTeacherId, $newStart, (int)$lesson['duration_minutes'], ['lesson_id' => $lessonId]
        );
        if ($conflict !== null) {
            throw new ConflictException($conflict);
        }

        $newLocationId = $locationId ?? (int)$lesson['effective_location_id'];

        if ($adHoc) {
            // Nothing to override against: the one-off owns these outright.
            self::pdo()->prepare(
                'UPDATE lessons SET start_datetime=?, teacher_user_id=?, location_id=? WHERE id=?'
            )->execute([$newStart, $newTeacherId, $newLocationId, $lessonId]);
        } else {
            // An override is only worth storing when it actually differs from
            // the reservation's own location.
            $locationOverride = $newLocationId === (int)$lesson['location_id'] ? null : $newLocationId;
            self::pdo()->prepare(
                'UPDATE lessons SET start_datetime=?, substitute_teacher_user_id=?, location_id_override=? WHERE id=?'
            )->execute([$newStart, $substituteId, $locationOverride, $lessonId]);
        }

        self::log($ctx, 'lesson.moved', [
            'lesson_id' => $lessonId,
            'start_datetime' => $newStart,
            'ad_hoc' => $adHoc,
            'teacher_user_id' => $newTeacherId,
            'location_id' => $newLocationId,
        ]);
    }

    /**
     * Change how long one lesson runs, without touching its standing booking.
     *
     * Lengthening can run into whatever comes next, so the new span is checked
     * against the effective teacher's other commitments before anything is
     * written.
     */
    public static function setLessonDuration(?UserContext $ctx, int $lessonId, int $durationMinutes): void {
        self::assertAdmin($ctx);
        $lesson = self::requireLesson($lessonId);

        if ($durationMinutes <= 0 || $durationMinutes > 240) {
            throw new InvalidArgumentException('Lesson length looks wrong.');
        }
        if ($durationMinutes === (int)$lesson['duration_minutes']) {
            return;
        }

        $conflict = ScheduleConflicts::occurrenceConflict(
            (int)$lesson['effective_teacher_user_id'],
            (string)$lesson['start_datetime'],
            $durationMinutes,
            ['lesson_id' => $lessonId]
        );
        if ($conflict !== null) {
            throw new ConflictException($conflict);
        }

        self::pdo()->prepare('UPDATE lessons SET duration_minutes=? WHERE id=?')
            ->execute([$durationMinutes, $lessonId]);
        self::log($ctx, 'lesson.duration_changed', [
            'lesson_id' => $lessonId, 'duration_minutes' => $durationMinutes,
        ]);
    }

    /**
     * Call a lesson off. The row stays — the family and the teacher still need
     * to see that it was scheduled and then cancelled — but it drops off the
     * admin calendar and stops holding the teacher's slot, so the time can be
     * used for something else.
     */
    /**
     * $reason is one of CANCEL_REASONS and decides whether the student is
     * owed a make-up ("rebookable"); for 'parent_24h' the admin decides and
     * passes $rebookable. A null reason records neither (how lessons were
     * cancelled before reasons existed) — the admin screens always give one.
     */
    public static function cancelLesson(?UserContext $ctx, int $lessonId, ?string $reason = null, ?bool $rebookable = null): void {
        self::assertAdmin($ctx);
        $lesson = self::requireLesson($lessonId);
        if (!empty($lesson['cancelled_at'])) {
            return; // Already cancelled; saying so twice helps nobody.
        }
        if ($reason !== null) {
            if (!isset(self::CANCEL_REASONS[$reason])) {
                throw new InvalidArgumentException('Please say why the lesson is being cancelled.');
            }
            $fixed = self::CANCEL_REASONS[$reason]['rebookable'];
            if ($fixed !== null) {
                $rebookable = $fixed;
            } elseif ($rebookable === null) {
                throw new InvalidArgumentException('Please say whether this lesson can be rebooked.');
            }
        } else {
            $rebookable = null;
        }
        self::pdo()->prepare(
            'UPDATE lessons SET cancelled_at=NOW(), cancelled_by_user_id=?, cancel_reason=?, cancel_rebookable=? WHERE id=?'
        )->execute([$ctx->id, $reason, $rebookable === null ? null : (int)$rebookable, $lessonId]);
        self::log($ctx, 'lesson.cancelled', [
            'lesson_id' => $lessonId, 'reason' => $reason, 'rebookable' => $rebookable,
        ]);
    }

    /** Why a one-off lesson is put on the calendar. Only a make-up uses a make-up credit. */
    public const ADHOC_REASONS = [
        'makeup' => 'Make-up lesson',
        'extra' => 'Extra lesson',
        'other' => 'Other',
    ];

    /** "Make-up lesson" — or "No reason recorded" for an older one-off. */
    public static function adhocReasonLabel(?string $reason): string {
        return self::ADHOC_REASONS[(string)$reason] ?? 'No reason recorded';
    }

    /**
     * A student's one-off lessons in a semester, newest first, with who added
     * each one — for the admin's student page.
     */
    public static function adHocLessonsForStudent(int $studentUserId, int $semesterId): array {
        $st = self::pdo()->prepare(
            'SELECT l.id, l.start_datetime, l.duration_minutes, l.adhoc_reason, l.adhoc_note, l.cancelled_at,
                    l.created_at, tu.first_name AS teacher_first_name, tu.last_name AS teacher_last_name,
                    cu.first_name AS created_by_first_name, cu.last_name AS created_by_last_name
             FROM lessons l
             LEFT JOIN users tu ON tu.id = l.teacher_user_id
             LEFT JOIN users cu ON cu.id = l.created_by_user_id
             WHERE l.semester_lesson_reservation_id IS NULL AND l.student_user_id = ? AND l.semester_id = ?
             ORDER BY l.start_datetime DESC'
        );
        $st->execute([$studentUserId, $semesterId]);
        return $st->fetchAll();
    }

    /**
     * Why a lesson is cancelled. 'rebookable': true/false when the reason
     * settles whether the student is owed a make-up, null when the admin
     * decides case by case.
     */
    public const CANCEL_REASONS = [
        'teacher' => ['label' => 'The teacher had to cancel', 'rebookable' => true],
        'rebook_planned' => ['label' => 'We are planning to rebook', 'rebookable' => true],
        'parent_24h' => ['label' => 'The parent cancelled with 24 hours notice', 'rebookable' => null],
        'parent_late' => ['label' => 'The parent cancelled without 24 hours notice', 'rebookable' => false],
    ];

    /** "The teacher had to cancel" — or "No reason recorded" for an older cancellation. */
    public static function cancelReasonLabel(?string $reason): string {
        return self::CANCEL_REASONS[(string)$reason]['label'] ?? 'No reason recorded';
    }

    /**
     * A student's make-up credits for a semester: lessons they are still owed
     * that no longer have a place on the calendar.
     *
     *   credits = entitled − on the calendar − cancelled and not rebookable
     *
     *   entitled        the lessons their weekly booking(s) generated, from
     *                   their first lesson date to the end of the semester;
     *   on the calendar every lesson of theirs this semester that is not
     *                   cancelled — held, missed, or still to come — including
     *                   one-off lessons added as a MAKE-UP, which is how a
     *                   credit is used. One-offs added as an extra lesson or
     *                   for another reason are outside this sum altogether;
     *   not rebookable  cancelled lessons the student is not owed a make-up
     *                   for (a cancellation with no reason recorded counts
     *                   here: nothing says a make-up was promised).
     *
     * So a rebookable cancellation is one credit, and booking a one-off
     * make-up lesson uses it. With no cancelled lessons there are none.
     *
     * Returns ['credits', 'entitled', 'on_calendar', 'not_rebookable',
     * 'rebookable', 'cancelled' => [lesson rows, newest first]].
     */
    public static function makeupCreditsForStudent(int $studentUserId, int $semesterId): array {
        $st = self::pdo()->prepare(
            "SELECT l.id, l.start_datetime, l.lesson_number, l.cancelled_at, l.cancel_reason, l.cancel_rebookable,
                    l.semester_lesson_reservation_id, l.adhoc_reason
             FROM lessons l
             LEFT JOIN semester_lesson_reservations r ON r.id = l.semester_lesson_reservation_id
             WHERE COALESCE(r.student_user_id, l.student_user_id) = ?
               AND COALESCE(r.semester_id, l.semester_id) = ?
               AND (r.id IS NULL OR r.status <> 'deleted')
             ORDER BY l.start_datetime DESC"
        );
        $st->execute([$studentUserId, $semesterId]);
        $entitled = $onCalendar = $notRebookable = $rebookable = 0;
        $cancelled = [];
        foreach ($st->fetchAll() as $lesson) {
            $isOneOff = $lesson['semester_lesson_reservation_id'] === null;
            if ($isOneOff && $lesson['adhoc_reason'] !== 'makeup') {
                continue; // an extra lesson neither uses a credit nor creates one
            }
            if (!$isOneOff && (int)$lesson['lesson_number'] > 0) {
                $entitled++;
            }
            if ($lesson['cancelled_at'] === null) {
                $onCalendar++;
                continue;
            }
            $cancelled[] = $lesson;
            if ($lesson['cancel_rebookable'] !== null && (int)$lesson['cancel_rebookable'] === 1) {
                $rebookable++;
            } else {
                $notRebookable++;
            }
        }
        return [
            'credits' => $cancelled ? max(0, $entitled - $onCalendar - $notRebookable) : 0,
            'entitled' => $entitled,
            'on_calendar' => $onCalendar,
            'not_rebookable' => $notRebookable,
            'rebookable' => $rebookable,
            'cancelled' => $cancelled,
        ];
    }

    /** Is this lesson called off? */
    public static function isCancelled(array $lesson): bool {
        return !empty($lesson['cancelled_at']);
    }

    /**
     * Attendance tri-state: true = attended, false = missed, null = unmarked.
     * Allowed for admins and the lesson's effective teacher.
     */
    public static function markAttendance(?UserContext $ctx, int $lessonId, ?bool $attended): void {
        $lesson = self::requireLesson($lessonId);
        self::assertAdminOrEffectiveTeacher($ctx, $lesson);

        $value = $attended === null ? null : ($attended ? 1 : 0);
        self::pdo()->prepare('UPDATE lessons SET attended=? WHERE id=?')->execute([$value, $lessonId]);
        self::log($ctx, 'lesson.attendance_marked', ['lesson_id' => $lessonId, 'attended' => $value]);
    }

    /**
     * Hand one lesson to another teacher for that week, or pass null to give
     * it back to the reservation's own teacher.
     *
     * A substitute who is already busy at that moment is refused: the whole
     * point of naming a cover is that they can actually be there. The lesson's
     * own teacher is refused too: a teacher cannot cover for themselves, and
     * "no substitute" is how the lesson goes back to them.
     */
    public static function setSubstituteTeacher(?UserContext $ctx, int $lessonId, ?int $teacherUserId): void {
        self::assertAdmin($ctx);
        $lesson = self::requireLesson($lessonId);
        if ($teacherUserId !== null) {
            $st = self::pdo()->prepare('SELECT 1 FROM teacher_profiles WHERE user_id=?');
            $st->execute([$teacherUserId]);
            if (!$st->fetchColumn()) {
                throw new InvalidArgumentException('The substitute must be a teacher.');
            }
            if ($teacherUserId === (int)$lesson['teacher_user_id']) {
                throw new InvalidArgumentException(
                    "That is the lesson's own teacher. Pick \"No substitute\" to give the lesson back to them."
                );
            }
            $conflict = ScheduleConflicts::occurrenceConflict(
                $teacherUserId,
                (string)$lesson['start_datetime'],
                (int)$lesson['duration_minutes'],
                ['lesson_id' => $lessonId]
            );
            if ($conflict !== null) {
                throw new ConflictException($conflict);
            }
        }
        self::pdo()->prepare('UPDATE lessons SET substitute_teacher_user_id=? WHERE id=?')
            ->execute([$teacherUserId, $lessonId]);
        self::log($ctx, 'lesson.substitute_set', ['lesson_id' => $lessonId, 'substitute_teacher_user_id' => $teacherUserId]);
    }

    /**
     * Hold one week somewhere other than the reservation's usual room — most
     * often because whoever is covering it works at the other building.
     *
     * Passing the reservation's own location (or null) clears the override
     * rather than storing one that says nothing, so "this lesson was moved"
     * always means what it looks like.
     */
    public static function setLocationOverride(?UserContext $ctx, int $lessonId, ?int $locationId): void {
        self::assertAdmin($ctx);
        $lesson = self::requireLesson($lessonId);

        if ($locationId !== null && $locationId > 0) {
            require_once __DIR__ . '/LocationManagement.php';
            if (!LocationManagement::find($locationId)) {
                throw new InvalidArgumentException('That location does not exist.');
            }
        }
        $override = ($locationId === null || $locationId <= 0 || $locationId === (int)$lesson['location_id'])
            ? null
            : $locationId;

        self::pdo()->prepare('UPDATE lessons SET location_id_override=? WHERE id=?')
            ->execute([$override, $lessonId]);
        self::log($ctx, 'lesson.location_override_set', ['lesson_id' => $lessonId, 'location_id' => $override]);
    }

    // ── Authorization ──────────────────────────────────────────────────────

    /** Admins, the effective teacher, the student, and the student's parents. */
    public static function canUserViewLesson(int $userId, int $lessonId): bool {
        $lesson = self::getLesson($lessonId);
        if (!$lesson) {
            return false;
        }
        $st = self::pdo()->prepare('SELECT is_admin FROM users WHERE id=? AND is_deleted=0');
        $st->execute([$userId]);
        $user = $st->fetch();
        if (!$user) {
            return false;
        }
        if (!empty($user['is_admin'])) {
            return true;
        }
        if (self::isEffectiveTeacher($userId, $lesson)) {
            return true;
        }
        if ((int)$lesson['student_user_id'] === $userId) {
            return true;
        }
        $st = self::pdo()->prepare('SELECT 1 FROM parenthood WHERE parent_user_id=? AND child_user_id=?');
        $st->execute([$userId, (int)$lesson['student_user_id']]);
        return (bool)$st->fetchColumn();
    }

    /**
     * Has this one occurrence drifted off the standing weekly slot — a
     * different time of day, or a different length, than its reservation?
     * That is what moveLesson leaves behind, and the calendars flag
     * it so nobody turns up at the usual hour. Needs a row from a query that
     * carries reservation_start_time / reservation_duration_minutes.
     */
    public static function isTimeMoved(array $lesson): bool {
        if (!isset($lesson['reservation_start_time'], $lesson['reservation_duration_minutes'])) {
            return false;
        }
        $lessonTime = substr((string)$lesson['start_datetime'], 11, 8);
        $reservationTime = substr((string)$lesson['reservation_start_time'], 0, 8);
        return $lessonTime !== $reservationTime
            || (int)$lesson['duration_minutes'] !== (int)$lesson['reservation_duration_minutes'];
    }

    /** "Substitute teacher: Grace Lin", or "" when the regular teacher has it. */
    public static function substituteNote(array $lesson): string {
        if (empty($lesson['substitute_teacher_user_id'])) {
            return '';
        }
        $name = trim(((string)($lesson['substitute_first_name'] ?? '')) . ' ' . ((string)($lesson['substitute_last_name'] ?? '')));
        return $name === '' ? '' : 'Substitute teacher: ' . $name;
    }

    /** Is $userId the lesson's effective teacher (substitute wins)? */
    public static function isEffectiveTeacher(int $userId, array $lesson): bool {
        $effective = $lesson['effective_teacher_user_id']
            ?? $lesson['substitute_teacher_user_id']
            ?? $lesson['teacher_user_id'] ?? 0;
        return (int)$effective === $userId;
    }

    // ── internals ─────────────────────────────────────────────────────────

    private static function requireLesson(int $lessonId): array {
        $lesson = self::getLesson($lessonId);
        if (!$lesson) {
            throw new NotFoundException('Lesson not found.');
        }
        return $lesson;
    }

    private static function assertAdminOrEffectiveTeacher(?UserContext $ctx, array $lesson): void {
        if (!$ctx) {
            throw new ForbiddenException('Login required');
        }
        if ($ctx->admin || self::isEffectiveTeacher($ctx->id, $lesson)) {
            return;
        }
        throw new ForbiddenException("Only the lesson's teacher or an admin may do that.");
    }

    private static function assertAdmin(?UserContext $ctx): void {
        if (!$ctx || !$ctx->admin) {
            throw new ForbiddenException('Admins only');
        }
    }

    private static function log(?UserContext $ctx, string $action, array $meta): void {
        try {
            ActivityLog::log($ctx, $action, $meta);
        } catch (\Throwable $e) {
            // Best-effort logging; never disrupt the main flow.
        }
    }

    /** canUserViewLesson as a refusal: NotFound for no such lesson, Forbidden otherwise. */
    public static function assertCanViewLesson(?UserContext $ctx, int $lessonId): void {
        if (!$ctx) {
            throw new ForbiddenException('Login required');
        }
        if (!self::getLesson($lessonId)) {
            throw new NotFoundException('Lesson not found.');
        }
        if (!self::canUserViewLesson($ctx->id, $lessonId)) {
            throw new ForbiddenException('That lesson is not yours to see.');
        }
    }
}
