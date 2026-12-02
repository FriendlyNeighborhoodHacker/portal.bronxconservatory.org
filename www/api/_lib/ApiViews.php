<?php
declare(strict_types=1);

/**
 * Responses that draw on more than one record, built the same way wherever
 * they appear: a student with their family and schedule, a lesson with its
 * notes and materials. Loading and permission stay in the management
 * classes; this only assembles.
 */
final class ApiViews {

    /** The row, or NotFoundException("<What> not found."). */
    public static function need(?array $row, string $what): array {
        if (!$row) {
            throw new NotFoundException($what . ' not found.');
        }
        return $row;
    }

    /** A users row that exists and is not deleted, or NotFoundException. */
    public static function needUser(int $userId, string $what = 'User'): array {
        $user = UserManagement::findById($userId);
        if (!$user || !empty($user['is_deleted'])) {
            throw new NotFoundException($what . ' not found.');
        }
        return $user;
    }

    /** A student: a live user with a student profile. Returns [users row, profile row]. */
    public static function needStudent(int $userId): array {
        $user = self::needUser($userId, 'Student');
        $profile = StudentTeacherManagement::findStudentProfile($userId);
        if (!$profile) {
            throw new NotFoundException('That person is not a student.');
        }
        return [$user, $profile];
    }

    /** A teacher: a live user with a teacher profile. Returns [users row, profile row]. */
    public static function needTeacher(int $userId): array {
        $user = self::needUser($userId, 'Teacher');
        $profile = StudentTeacherManagement::findTeacherProfile($userId);
        if (!$profile) {
            throw new NotFoundException('That person is not a teacher.');
        }
        return [$user, $profile];
    }

    public static function currentSemesterId(): ?int {
        $semester = SemesterManagement::resolveDefaultSemester();
        return $semester ? (int)$semester['id'] : null;
    }

    /** The semester with its locations and each one's declared class days. */
    public static function semesterDetail(array $semester, bool $withFees): array {
        $id = (int)$semester['id'];
        return ApiSerialize::semester($semester, $withFees, self::currentSemesterId()) + [
            'locations' => ApiSerialize::list(SemesterManagement::activeLocations($id), [ApiSerialize::class, 'location']),
            'class_days' => ApiSerialize::list(SemesterManagement::locationWeekdays($id), [ApiSerialize::class, 'locationWeekday']),
        ];
    }

    /** What a balance summary says, as the API words it. */
    public static function balanceSummary(int $studentUserId): array {
        $summary = Billing::balanceSummaryForStudent($studentUserId);
        return [
            'balance_cents' => (int)$summary['balance_cents'],
            'due_cents' => (int)$summary['due_cents'],
            'has_charges' => (bool)$summary['has_charges'],
            'past_due' => (bool)$summary['behind'],
            'past_due_reasons' => $summary['behind_reasons'],
            'semesters' => array_map(fn(array $row) => [
                'semester_id' => $row['semester_id'], 'label' => $row['label'],
                'charged_cents' => $row['charged_cents'], 'paid_cents' => $row['paid_cents'], 'balance_cents' => $row['balance_cents'],
                'on_installment_plan' => $row['on_installment_plan'], 'past_due' => $row['behind'], 'past_due_reason' => $row['behind_reason'],
                'next_due' => $row['next_due'], 'second_installment_due_date' => $row['second_installment_due_date'],
            ], $summary['semesters']),
        ];
    }

    /**
     * A student, as much as $ctx may see: an admin everything; the family
     * everything but the demographic; a teacher who teaches them their name,
     * instruments and the lessons they share.
     */
    public static function studentDetail(UserContext $ctx, int $studentUserId, int $semesterId): array {
        [$user, $profile] = self::needStudent($studentUserId);
        StudentTeacherManagement::assertCanViewStudent($ctx, $studentUserId);
        $instruments = InstrumentCatalog::namesForStudent($studentUserId);
        $family = $ctx->admin || $ctx->id === $studentUserId || StudentTeacherManagement::isParentOf($ctx->id, $studentUserId);
        $reservations = ReservationManagement::reservationsForStudent($studentUserId, $semesterId);
        if (!$family) {
            $reservations = array_values(array_filter($reservations, fn(array $r) => (int)$r['teacher_user_id'] === $ctx->id));
            return ['student' => ApiSerialize::studentForTeacher($user) + ['instruments' => $instruments],
                    'semester_id' => $semesterId,
                    'reservations' => ApiSerialize::list($reservations, [ApiSerialize::class, 'reservation'])];
        }
        return [
            'student' => ApiSerialize::user($user) + ['instruments' => $instruments, 'profile' => ApiSerialize::studentProfile($profile, $ctx->admin)],
            'parents' => ApiSerialize::list(StudentTeacherManagement::parentsOfStudent($studentUserId), [ApiSerialize::class, 'person']),
            'semester_id' => $semesterId,
            'reservations' => ApiSerialize::list($reservations, [ApiSerialize::class, 'reservation']),
            'balance' => self::balanceSummary($studentUserId),
            'parent_credit_available_cents' => Billing::parentCreditAvailableForStudent($studentUserId),
            'makeup_credits' => (int)LessonManagement::makeupCreditsForStudent($studentUserId, $semesterId)['credits'],
        ];
    }

    /** A lesson with its notes and materials. The caller has checked who may see it. */
    public static function lessonDetail(int $lessonId): array {
        $lesson = self::need(LessonManagement::getLesson($lessonId), 'Lesson');
        return [
            'lesson' => ApiSerialize::lesson($lesson),
            'notes' => ApiSerialize::list(NotesManagement::lessonNotesForLesson($lessonId), [ApiSerialize::class, 'lessonNote']),
            'materials' => ApiSerialize::list(ResourceManagement::resourcesForLesson($lessonId), [ApiSerialize::class, 'lessonMaterial']),
        ];
    }

    /** A review of charges or a reversal (Billing::...Review), ready to send: what to send back, in words. */
    public static function review(array $review): array {
        return $review + ['expected_total_cents' => (int)$review['total_cents']];
    }

    /** Parameters named ..._cents on a semester -> the dollar strings SemesterManagement stores. */
    public static function semesterPricing(array $params, array $current = []): array {
        $pricing = [];
        foreach (ApiSerialize::FEE_COLUMNS as $column) {
            if (array_key_exists($column . '_cents', $params)) {
                $cents = (int)($params[$column . '_cents'] ?? 0);
                if ($cents < 0) {
                    throw new InvalidArgumentException(ucfirst(str_replace('_', ' ', $column)) . ' cannot be negative.');
                }
                $pricing[$column] = number_format($cents / 100, 2, '.', '');
            } else {
                $pricing[$column] = (string)($current[$column] ?? '0');
            }
        }
        $pricing['lessons_per_semester'] = (int)($params['lessons_per_semester'] ?? $current['lessons_per_semester'] ?? 15);
        return $pricing;
    }

    /** Instrument ids that all exist (the catalog is a fixed list), or InvalidArgumentException. */
    public static function instrumentIds(array $ids): array {
        $known = array_map(fn(array $i): int => (int)$i['id'], InstrumentCatalog::all());
        $unknown = array_diff($ids, $known);
        if ($unknown) {
            throw new InvalidArgumentException('Unknown instrument id: ' . implode(', ', $unknown) . '. See list_instruments.');
        }
        return array_values(array_unique($ids));
    }

    /**
     * Before creating someone: refuse when an active person with the same
     * name is already here, unless the caller has looked and says it is
     * someone else, or the email names an existing account (which is then
     * adopted, not duplicated).
     */
    public static function assertNotADuplicate(array $p): void {
        if (!empty($p['allow_duplicate'])) {
            return;
        }
        if (($p['email'] ?? '') !== '' && UserManagement::findByEmailAnyState($p['email'])) {
            return;
        }
        $matches = UserManagement::findActiveByName($p['first_name'], $p['last_name']);
        if (!$matches) {
            return;
        }
        $described = array_map(function (array $m): string {
            $what = array_keys(array_filter(['a student' => $m['is_student'], 'a teacher' => $m['is_teacher'], 'a parent' => $m['is_parent']]));
            return 'id ' . (int)$m['id'] . ($what ? ', ' . implode(' and ', $what) : '') . (($m['email'] ?? '') !== '' ? ', ' . $m['email'] : '');
        }, $matches);
        throw new ConflictException(
            'Someone named ' . trim($p['first_name'] . ' ' . $p['last_name']) . ' is already here (' . implode('; ', $described)
            . '). If this is the same person, use that record. If it really is someone else, send allow_duplicate=1.'
        );
    }

    /** The person fields an update_ endpoint was sent (and only those). */
    public const PERSON_FIELDS = ['first_name', 'last_name', 'suffix', 'preferred_name', 'email', 'secondary_email', 'cell_phone', 'home_phone',
        'preferred_contact_method', 'address_street_1', 'address_street_2', 'address_city', 'address_state', 'address_zip',
        'emergency_contact_name', 'emergency_contact_phone', 'medical_notes'];

    /** "Ana Reyes <ana@example.org>" for a typeahead row. */
    public static function label(array $row): string {
        $name = trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? ''));
        return $name . ((string)($row['email'] ?? '') !== '' ? ' <' . $row['email'] . '>' : '');
    }

    /** One ledger line by id, from the student's ledger. */
    public static function ledgerEntry(int $studentUserId, int $entryId): ?array {
        foreach (Billing::ledgerForStudent($studentUserId) as $entry) {
            if ((int)$entry['id'] === $entryId) {
                return ApiSerialize::ledgerEntry($entry);
            }
        }
        return null;
    }

    /** An optional semester id that must exist when given. */
    public static function optionalSemesterId(array $p, string $name = 'semester_id'): ?int {
        if (!isset($p[$name])) {
            return null;
        }
        self::need(SemesterManagement::find($p[$name]), 'Semester');
        return $p[$name];
    }

    /**
     * The API's `students` list for converting a lead
     * ([{lead_student_id, instrument_id?, date_of_birth?, slot?: {teacher_user_id,
     * location_id, day_of_week, start_time, duration_minutes?, semester_id?}}])
     * as LeadManagement::convertLead's $options.
     */
    public static function leadConversionOptions(int $leadId, array $students): array {
        $known = array_map(fn(array $s): int => (int)$s['id'], LeadManagement::studentsForLead($leadId));
        $options = ['students' => []];
        foreach ($students as $entry) {
            if (!is_array($entry) || !isset($entry['lead_student_id'])) {
                throw new ApiException('bad_request', 'Each entry of students needs a lead_student_id (see get_lead).');
            }
            $leadStudentId = (int)$entry['lead_student_id'];
            if (!in_array($leadStudentId, $known, true)) {
                throw new NotFoundException('Lead student ' . $leadStudentId . ' is not on this lead.');
            }
            $option = [];
            if (!empty($entry['instrument_id'])) {
                $option['instrument_id'] = self::instrumentIds([(int)$entry['instrument_id']])[0];
            }
            if (!empty($entry['date_of_birth'])) {
                $dob = (string)$entry['date_of_birth'];
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
                if (!$parsed || $parsed->format('Y-m-d') !== $dob) {
                    throw new ApiException('bad_request', 'date_of_birth must be YYYY-MM-DD.');
                }
                $option['date_of_birth'] = $dob;
            }
            $slot = $entry['slot'] ?? null;
            if (is_array($slot) && $slot) {
                foreach (['teacher_user_id', 'location_id', 'day_of_week', 'start_time'] as $needed) {
                    if (!isset($slot[$needed]) || $slot[$needed] === '') {
                        throw new ApiException('bad_request', 'A slot needs teacher_user_id, location_id, day_of_week and start_time.');
                    }
                }
                $reservation = [
                    'teacher_user_id' => (int)$slot['teacher_user_id'], 'location_id' => (int)$slot['location_id'],
                    'day_of_week' => (int)$slot['day_of_week'], 'start_time' => (string)$slot['start_time'],
                    'duration_minutes' => (int)($slot['duration_minutes'] ?? 0),
                ];
                if (!empty($slot['semester_id'])) {
                    self::need(SemesterManagement::find((int)$slot['semester_id']), 'Semester');
                    $reservation['semester_id'] = (int)$slot['semester_id'];
                } else {
                    $lead = LeadManagement::findLead($leadId);
                    $reservation['semester_id'] = !empty($lead['semester_id']) ? (int)$lead['semester_id']
                        : (self::currentSemesterId() ?? throw new NotFoundException('No semester has been set up yet.'));
                }
                $option['reservation'] = $reservation;
            }
            $options['students'][$leadStudentId] = $option;
        }
        return $options;
    }

    /** An uncompleted form's stored contact and address, overlaid with what the request sent. */
    public static function inquiryContactAndAddress(array $current, array $p): array {
        $pick = fn(string $key) => array_key_exists($key, $p) ? $p[$key] : ($current[$key] ?? null);
        $contact = ['first_name' => (string)$pick('first_name'), 'last_name' => (string)$pick('last_name'), 'email' => (string)$pick('email'),
                    'phone' => (string)$pick('phone'), 'newsletter_opt_in' => !empty($pick('newsletter_opt_in')), 'sms_consent' => !empty($pick('sms_consent'))];
        $address = [];
        foreach (['address_country', 'address_street_1', 'address_street_2', 'address_city', 'address_state', 'address_zip'] as $key) {
            $address[$key] = (string)($pick($key) ?? '');
        }
        if ($address['address_country'] === '' && implode('', $address) !== '') {
            $address['address_country'] = InquiryManagement::DEFAULT_COUNTRY;
        }
        // Outside the US the state is free text, which the form posts as the province.
        $address['address_province'] = $address['address_state'];
        return [$contact, $address];
    }
}
