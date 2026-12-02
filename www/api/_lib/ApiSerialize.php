<?php
declare(strict_types=1);

/**
 * One serializer per resource (docs/api-spec.md §1), so a Lesson or a
 * Student looks the same wherever it appears. Every serializer is a
 * whitelist: a field reaches a response only by being named here, which is
 * what keeps password hashes, tokens and file contents out, and means a new
 * database column is not exposed by accident. Ids are integers, flags
 * booleans, money integer cents in fields named ..._cents, datetimes
 * ISO-8601 in the site's time zone, dates YYYY-MM-DD, times HH:MM.
 */
final class ApiSerialize {

    /** The semesters columns that hold a price in dollars; the API speaks cents (<column>_cents). */
    public const FEE_COLUMNS = [
        'registration_fee', 'lesson_fee_30_minutes', 'lesson_fee_60_minutes', 'guitar_ensemble_fee',
        'lesson_fee_30_minutes_nonresident', 'lesson_fee_60_minutes_nonresident', 'guitar_ensemble_fee_nonresident',
        'recital_fee', 'installment_plan_fee',
    ];

    /**
     * Copy the named columns of a database row, cast by kind. $spec maps a
     * kind (int, bool, str, datetime, time) to column names; a name given as
     * 'out' => 'column' renames. Columns the row does not have are left out,
     * so one serializer serves both the list and the detail query.
     */
    public static function row(array $row, array $spec): array {
        $out = [];
        foreach ($spec as $kind => $names) {
            foreach ($names as $outName => $column) {
                $outName = is_int($outName) ? $column : $outName;
                if (!array_key_exists($column, $row)) {
                    continue;
                }
                $v = $row[$column];
                $out[$outName] = $v === null ? null : match ($kind) {
                    'int' => (int)$v,
                    'bool' => (bool)$v,
                    'datetime' => self::datetime((string)$v),
                    'time' => self::time((string)$v),
                    default => (string)$v,
                };
            }
        }
        return $out;
    }

    /** 'Y-m-d H:i:s' in the site's time zone -> ISO-8601 with its offset; null for an empty value. */
    public static function datetime(?string $value): ?string {
        if ($value === null || trim($value) === '' || str_starts_with($value, '0000')) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->format('c');
        } catch (\Throwable $e) {
            return $value;
        }
    }

    /** '19:00:00' -> '19:00'. */
    public static function time(?string $value): ?string {
        return ($value === null || $value === '') ? null : substr($value, 0, 5);
    }

    /** A decimal dollar column ('420.00') as integer cents. */
    public static function dollarsToCents(mixed $dollars): int {
        return (int)round((float)$dollars * 100);
    }

    public static function list(array $rows, callable $serializer): array {
        return array_values(array_map($serializer, $rows));
    }

    /** "Ana Reyes" from a row's <prefix>first_name / <prefix>last_name, or null when it has neither. */
    public static function name(array $row, string $prefix = ''): ?string {
        if (!array_key_exists($prefix . 'first_name', $row) && !array_key_exists($prefix . 'last_name', $row)) {
            return null;
        }
        $name = trim((string)($row[$prefix . 'first_name'] ?? '') . ' ' . (string)($row[$prefix . 'last_name'] ?? ''));
        return $name === '' ? null : $name;
    }

    /** {id, name} for a person a row refers to by <prefix>user_id + <prefix>first_name/last_name. */
    private static function personRef(array $row, string $idColumn, string $prefix): ?array {
        if (!isset($row[$idColumn])) {
            return null;
        }
        return ['id' => (int)$row[$idColumn], 'name' => self::name($row, $prefix)];
    }

    public static function dayName(?int $dayOfWeek): ?string {
        return $dayOfWeek === null ? null : SemesterManagement::dayName($dayOfWeek);
    }

    // ── People ─────────────────────────────────────────────────────────────

    /**
     * A full users row, for someone allowed to see all of it (an admin, the
     * person, their parent). Never the password hash or any token.
     */
    public static function user(array $u): array {
        $out = self::row($u, [
            'int' => ['id'],
            'str' => ['first_name', 'last_name', 'suffix', 'preferred_name', 'email', 'secondary_email', 'cell_phone', 'home_phone',
                      'preferred_contact_method', 'address_street_1', 'address_street_2', 'address_city', 'address_state', 'address_zip',
                      'emergency_contact_name', 'emergency_contact_phone', 'medical_notes'],
            'bool' => ['is_admin', 'is_developer', 'is_deleted'],
            'datetime' => ['created_at'],
        ]);
        $out['name'] = self::name($u);
        if (array_key_exists('password_hash', $u)) {
            $out['can_sign_in'] = (string)$u['password_hash'] !== '';
        } elseif (array_key_exists('has_password', $u)) {
            $out['can_sign_in'] = (bool)$u['has_password'];
        }
        if (array_key_exists('email_verified_at', $u)) {
            $out['email_verified'] = $u['email_verified_at'] !== null;
        }
        if (array_key_exists('photo_public_file_id', $u)) {
            $out['photo_url'] = self::photoUrl($u['photo_public_file_id']);
        }
        return $out;
    }

    /** The few fields that identify a person in a list or beside something else. */
    public static function person(array $u): array {
        $out = self::row($u, [
            'int' => ['id'],
            'str' => ['first_name', 'last_name', 'preferred_name', 'email', 'cell_phone', 'role', 'gender'],
            'bool' => ['is_parent', 'is_teacher', 'is_student'],
        ]);
        $out['name'] = self::name($u);
        if (array_key_exists('photo_public_file_id', $u)) {
            $out['photo_url'] = self::photoUrl($u['photo_public_file_id']);
        }
        if (isset($u['instruments']) && is_array($u['instruments'])) {
            $out['instruments'] = array_values(array_map('strval', $u['instruments']));
        }
        if (isset($u['parents']) && is_array($u['parents'])) {
            $out['parents'] = self::list($u['parents'], [self::class, 'person']);
        }
        return $out;
    }

    /** What a teacher sees of a student they teach: who they are, not how to bill or treat them. */
    public static function studentForTeacher(array $u): array {
        return ['id' => (int)$u['id'], 'first_name' => (string)$u['first_name'], 'last_name' => (string)$u['last_name'],
                'preferred_name' => $u['preferred_name'] ?? null, 'name' => self::name($u),
                'photo_url' => self::photoUrl($u['photo_public_file_id'] ?? null)];
    }

    /** A student_profiles row. $withDemographic: admins only (it is never shown to families or teachers). */
    public static function studentProfile(?array $profile, bool $withDemographic = false): ?array {
        if (!$profile) {
            return null;
        }
        $out = self::row($profile, [
            'str' => ['date_of_birth', 'class_of', 'experience_level', 'school_name', 'grade'],
            'bool' => ['date_of_birth_is_approximate'],
        ]);
        if (isset($out['class_of'])) {
            $out['class_of'] = (int)$out['class_of'];
        }
        if ($withDemographic) {
            $out['demographic'] = $profile['demographic'] ?? null;
        }
        return $out;
    }

    public static function teacherProfile(?array $profile): ?array {
        return $profile ? self::row($profile, ['str' => ['bio', 'gender']]) : null;
    }

    public static function photoUrl(mixed $publicFileId): ?string {
        $id = (int)($publicFileId ?? 0);
        if ($id <= 0) {
            return null;
        }
        $path = Files::profilePhotoUrl($id);
        return $path === '' ? null : Settings::absoluteUrl($path);
    }

    // ── Semesters and places ───────────────────────────────────────────────

    /** A semester. $withFees: its prices (admins; families are quoted through the registration pages). */
    public static function semester(array $s, bool $withFees = false, ?int $currentSemesterId = null): array {
        $out = self::row($s, ['int' => ['id', 'year', 'lessons_per_semester'], 'str' => ['season', 'start_date', 'end_date']]);
        $out['label'] = SemesterManagement::label($s);
        if ($currentSemesterId !== null) {
            $out['is_current'] = (int)$s['id'] === $currentSemesterId;
        }
        if ($withFees) {
            foreach (self::FEE_COLUMNS as $column) {
                $out[$column . '_cents'] = self::dollarsToCents($s[$column] ?? 0);
            }
            $out['second_installment_due_date'] = $s['second_installment_due_date'] ?? null;
        }
        return $out;
    }

    public static function location(array $l): array {
        return self::row($l, ['int' => ['id'], 'str' => ['name', 'address'], 'bool' => ['is_online', 'is_active']]);
    }

    /** A declared class day of a location: semester_location_weekdays. */
    public static function locationWeekday(array $w): array {
        $out = self::row($w, ['int' => ['location_id', 'day_of_week'], 'str' => ['location_name'], 'time' => ['start_time', 'end_time']]);
        $out['day_name'] = self::dayName((int)$w['day_of_week']);
        return $out;
    }

    /** One class date of a location: semester_location_dates. */
    public static function classDate(array $d): array {
        $out = self::row($d, ['int' => ['id', 'semester_id', 'location_id'], 'str' => ['location_name', 'date', 'title'], 'time' => ['start_time', 'end_time']]);
        $out['is_active'] = (string)$d['status'] === 'active';
        $out['day_of_week'] = (int)date('w', strtotime((string)$d['date']));
        $out['day_name'] = self::dayName($out['day_of_week']);
        return $out;
    }

    /** One (location, teacher, day) assignment: a column of that day's schedule grid. */
    public static function locationTeacher(array $c): array {
        $out = self::row($c, ['int' => ['location_id', 'teacher_user_id', 'day_of_week', 'sort_order'], 'str' => ['location_name', 'room'],
                              'bool' => ['is_online' => 'location_is_online']]);
        $out['teacher_name'] = self::name($c, 'teacher_');
        if (isset($out['day_of_week'])) {
            $out['day_name'] = self::dayName($out['day_of_week']);
        }
        return $out;
    }

    // ── The schedule ───────────────────────────────────────────────────────

    /** A standing weekly reservation. Names appear when the query carried them. */
    public static function reservation(array $r): array {
        $out = self::row($r, [
            'int' => ['id', 'semester_id', 'student_user_id', 'teacher_user_id', 'location_id', 'day_of_week', 'duration_minutes'],
            'str' => ['status', 'first_lesson_date', 'location_name'],
            'time' => ['start_time'],
            'datetime' => ['created_at', 'updated_at'],
        ]);
        $out['day_name'] = self::dayName((int)$r['day_of_week']);
        $out['student_name'] = self::name($r, 'student_');
        $out['teacher_name'] = self::name($r, 'teacher_');
        return array_filter($out, fn($v, $k) => $v !== null || !in_array($k, ['student_name', 'teacher_name'], true), ARRAY_FILTER_USE_BOTH);
    }

    /** A standing weekly hold block (a teacher's non-lesson time, or a group class). */
    public static function holdBlockReservation(array $h): array {
        $out = self::row($h, [
            'int' => ['id', 'semester_id', 'teacher_user_id', 'location_id', 'day_of_week', 'duration_minutes'],
            'str' => ['status', 'title', 'block_type', 'location_name'],
            'time' => ['start_time'],
        ]);
        $out['day_name'] = self::dayName((int)$h['day_of_week']);
        $out['teacher_name'] = self::name($h, 'teacher_');
        return $out;
    }

    /** One dated hold block. */
    public static function holdBlock(array $b): array {
        $out = self::row($b, [
            'int' => ['id', 'semester_id', 'teacher_user_id', 'location_id', 'duration_minutes',
                      'hold_block_reservation_id' => 'semester_hold_block_reservation_id'],
            'str' => ['location_name', 'title' => 'effective_title', 'block_type' => 'effective_block_type'],
            'bool' => ['is_one_off' => 'is_ad_hoc'],
            'datetime' => ['starts_at' => 'start_datetime'],
        ]);
        $out['date'] = substr((string)$b['start_datetime'], 0, 10);
        $out['start_time'] = substr((string)$b['start_datetime'], 11, 5);
        $out['teacher_name'] = self::name($b, 'teacher_');
        return $out;
    }

    /**
     * One lesson on the calendar, from LessonManagement's shared SELECT.
     * `teacher` is the standing teacher and `substitute` whoever covers this
     * week; effective_teacher_user_id is who actually teaches it.
     */
    public static function lesson(array $l): array {
        $out = self::row($l, [
            'int' => ['id', 'semester_id', 'reservation_id' => 'semester_lesson_reservation_id', 'duration_minutes', 'lesson_number',
                      'effective_teacher_user_id', 'cancelled_by_user_id'],
            'str' => ['cancel_reason', 'adhoc_reason', 'adhoc_note', 'room'],
            'bool' => ['is_one_off' => 'is_ad_hoc', 'attended', 'cancel_rebookable'],
            'datetime' => ['starts_at' => 'start_datetime', 'cancelled_at'],
        ]);
        $out['date'] = substr((string)$l['start_datetime'], 0, 10);
        $out['start_time'] = substr((string)$l['start_datetime'], 11, 5);
        $out['day_name'] = self::dayName((int)date('w', strtotime((string)$l['start_datetime'])));
        $out['student'] = ['id' => (int)$l['student_user_id'], 'name' => self::name($l, 'student_'), 'preferred_name' => $l['student_preferred_name'] ?? null];
        $out['teacher'] = self::personRef($l, 'teacher_user_id', 'teacher_');
        $out['substitute'] = self::personRef($l, 'substitute_teacher_user_id', 'substitute_');
        $out['location'] = ['id' => (int)$l['effective_location_id'], 'name' => (string)$l['location_name'], 'is_online' => !empty($l['is_online'])];
        $out['location_changed_this_week'] = !empty($l['location_id_override']);
        $out['time_moved_this_week'] = LessonManagement::isTimeMoved($l);
        $out['is_cancelled'] = LessonManagement::isCancelled($l);
        if ($out['is_cancelled']) {
            $out['cancel_reason_label'] = LessonManagement::cancelReasonLabel($l['cancel_reason'] ?? null);
        }
        return $out;
    }

    /** A lesson note with its author. */
    public static function lessonNote(array $n): array {
        $out = self::row($n, ['int' => ['id', 'lesson_id'], 'str' => ['body'], 'datetime' => ['created_at', 'lesson_starts_at' => 'start_datetime']]);
        $out['author'] = ['id' => (int)$n['created_by_user_id'], 'name' => self::name($n, 'author_')];
        return $out;
    }

    /** A lesson material: a link, or an uploaded file (its name and size, never its contents). */
    public static function lessonMaterial(array $r): array {
        $out = self::row($r, ['int' => ['id', 'lesson_id', 'added_by_user_id' => 'created_by_user_id', 'lesson_number'],
                              'str' => ['type' => 'resource_type', 'title', 'url'],
                              'datetime' => ['created_at', 'lesson_starts_at' => 'lesson_datetime']]);
        $out['added_by_name'] = self::name($r, 'uploader_');
        if (($r['resource_type'] ?? '') === 'file') {
            $out['file'] = ['filename' => $r['original_filename'] ?? null, 'content_type' => $r['content_type'] ?? null,
                            'bytes' => isset($r['byte_length']) ? (int)$r['byte_length'] : null,
                            'download_path' => '/api/lessons/download_lesson_material.php?id=' . (int)$r['id']];
        }
        return $out;
    }

    // ── Money ──────────────────────────────────────────────────────────────

    /** One ledger line. A debit is a charge; a credit is a payment, scholarship or adjustment. */
    public static function ledgerEntry(array $e): array {
        $out = self::row($e, [
            'int' => ['id', 'student_user_id' => 'for_student_user_id', 'amount_cents', 'semester_id', 'created_by_user_id'],
            'str' => ['entry_date', 'accounting_type', 'entry_type', 'description'],
            'datetime' => ['created_at'],
        ]);
        $out['semester_label'] = isset($e['season'], $e['year']) ? ucfirst((string)$e['season']) . ' ' . (int)$e['year'] : null;
        $out['created_by_name'] = self::name($e, 'created_by_');
        $out['paid_online'] = !empty($e['stripe_checkout_session_id']) || !empty($e['stripe_payment_intent_id']);
        return $out;
    }

    /** One line of a parent's credit: a credit adds to it, a debit is credit used for a child. */
    public static function parentCreditEntry(array $e): array {
        $out = self::row($e, [
            'int' => ['id', 'parent_user_id', 'amount_cents', 'semester_id', 'applied_to_student_user_id', 'ledger_entry_id', 'created_by_user_id'],
            'str' => ['entry_date', 'accounting_type', 'description'],
            'datetime' => ['created_at'],
        ]);
        $out['applied_to_student_name'] = self::name($e, 'student_');
        $out['created_by_name'] = self::name($e, 'created_by_');
        return $out;
    }

    // ── Leads ──────────────────────────────────────────────────────────────

    public static function lead(array $l): array {
        $out = self::row($l, [
            'int' => ['id', 'semester_id', 'amount_quoted_cents', 'amount_due_now_cents', 'amount_paid_cents', 'converted_parent_user_id'],
            'str' => ['status', 'source', 'parent_first_name', 'parent_last_name', 'email', 'phone', 'address_country', 'address_street_1',
                      'address_street_2', 'address_city', 'address_state', 'address_zip', 'location_preference', 'scheduling_notes',
                      'semester_label', 'owned_instruments_other', 'music_background', 'theory_program_interest', 'theory_knowledge',
                      'referral_source', 'inquiry_comments'],
            'bool' => ['sms_consent', 'newsletter_opt_in', 'installment_plan', 'nonresident_pricing'],
            'datetime' => ['policies_agreed_at', 'paid_at', 'converted_at', 'created_at', 'updated_at'],
        ]);
        $out['parent_name'] = trim((string)$l['parent_first_name'] . ' ' . (string)$l['parent_last_name']);
        foreach (['preferred_days', 'availability_blocks', 'owned_instruments', 'quote' => 'quote_json'] as $outName => $column) {
            $outName = is_int($outName) ? $column : $outName;
            if (array_key_exists($column, $l)) {
                $decoded = json_decode((string)($l[$column] ?? ''), true);
                $out[$outName] = is_array($decoded) ? $decoded : [];
            }
        }
        if (isset($l['season'], $l['year'])) {
            $out['registration_semester_label'] = ucfirst((string)$l['season']) . ' ' . (int)$l['year'];
        }
        if (isset($l['students']) && is_array($l['students'])) {
            $out['students'] = self::list($l['students'], [self::class, 'leadStudent']);
        }
        return $out;
    }

    public static function leadStudent(array $s): array {
        $out = self::row($s, [
            'int' => ['id', 'lead_id', 'class_of', 'age', 'lesson_length_minutes', 'converted_student_user_id'],
            'str' => ['first_name', 'last_name', 'enrollment_status', 'instrument', 'instruments_other'],
            'bool' => ['guitar_ensemble'],
        ]);
        $decoded = json_decode((string)($s['instruments_of_interest'] ?? ''), true);
        $out['instruments_of_interest'] = is_array($decoded) ? $decoded : [];
        $out['suggested_instrument_id'] = LeadManagement::defaultInstrumentIdForLeadStudent($s);
        return $out;
    }

    /** A note on a lead or on an uncompleted form. */
    public static function staffNote(array $n): array {
        $out = self::row($n, ['int' => ['id', 'created_by_user_id'], 'str' => ['body', 'status_after'], 'datetime' => ['created_at']]);
        $out['author_name'] = self::name($n, 'author_');
        return $out;
    }

    public static function incompleteInquiry(array $i): array {
        return self::row($i, [
            'int' => ['id', 'last_step_completed'],
            'str' => ['source', 'first_name', 'last_name', 'email', 'phone', 'address_country', 'address_street_1', 'address_street_2',
                      'address_city', 'address_state', 'address_zip'],
            'bool' => ['newsletter_opt_in', 'sms_consent'],
            'datetime' => ['created_at', 'updated_at'],
        ]);
    }

    // ── Content, logs, tokens ──────────────────────────────────────────────

    public static function announcement(array $a): array {
        $out = self::row($a, ['int' => ['id', 'created_by_user_id'], 'str' => ['title', 'body', 'valid_until'], 'datetime' => ['created_at']]);
        $out['is_active'] = (string)$a['valid_until'] >= date('Y-m-d');
        return $out;
    }

    public static function emailTemplate(array $t): array {
        $out = self::row($t, ['str' => ['key' => 'template_key', 'name', 'description', 'subject', 'body_markdown'], 'datetime' => ['updated_at']]);
        $variables = json_decode((string)($t['available_variables'] ?? ''), true);
        $out['available_variables'] = is_array($variables) ? array_values(array_map('strval', $variables)) : [];
        $out['updated_by_name'] = self::name($t, 'updated_by_');
        return $out;
    }

    public static function activity(array $a): array {
        $out = self::row($a, ['int' => ['id', 'user_id', 'api_token_id'], 'str' => ['action_type', 'via', 'api_token_name'], 'datetime' => ['created_at']]);
        $out['details'] = is_array($a['metadata'] ?? null) ? $a['metadata'] : (json_decode((string)($a['json_metadata'] ?? ''), true) ?: new stdClass());
        return $out;
    }

    public static function emailSent(array $e, bool $withBody = false): array {
        return self::row($e, ['int' => ['id', 'sent_by_user_id'], 'str' => array_merge(['to_email', 'to_name', 'cc_email', 'subject', 'error_message'], $withBody ? ['body_html'] : []),
                              'bool' => ['success'], 'datetime' => ['created_at']]);
    }

    /** A token as its owner sees it listed. Never the token or its hash. */
    public static function token(array $t): array {
        $out = self::row($t, ['int' => ['id'], 'str' => ['name', 'kind', 'scopes'], 'datetime' => ['created_at', 'last_used_at', 'expires_at', 'revoked_at']]);
        $out['access'] = ApiTokens::describeScopes((string)$t['scopes']);
        return $out;
    }
}
