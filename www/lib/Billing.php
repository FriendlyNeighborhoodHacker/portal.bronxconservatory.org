<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/SemesterManagement.php';

// Light accounting so balances are explainable. Every row is a ledger entry
// in integer cents; a student's balance = SUM(debits) - SUM(credits).
// Confirming a semester reservation posts the registration / lessons /
// recital-fee / installment-plan-fee debits; payments, scholarships, and
// adjustments are credits.
class Billing {

    public const ENTRY_TYPES = ['registration', 'lessons', 'recital_fee', 'installment_plan_fee', 'payment', 'scholarship_application', 'other'];

    /** The entry types auto-posted when a semester reservation is confirmed. */
    private const CONFIRMATION_CHARGES = ['registration', 'lessons', 'recital_fee', 'installment_plan_fee'];

    private static function pdo(): PDO {
        return pdo();
    }

    // ── Semester confirmation charges ─────────────────────────────────────

    /**
     * Post the semester's charges (registration + lessons + recital fee, from
     * the semester row) as debits on the student's ledger. The installment
     * plan fee is included only when the admin opted the family in
     * ($includeInstallmentFee) — otherwise the daily sweep applies it later if
     * the balance goes unpaid. Idempotent per (student, semester, entry_type):
     * a student confirming a second reservation in the same semester (e.g. a
     * second instrument) is not charged twice.
     *
     * $lessonCount is set only for a late start: the lesson fee is then
     * charged per lesson for that many lessons instead of the full package.
     */
    public static function postSemesterConfirmationCharges(?UserContext $ctx, int $studentUserId, int $semesterId, int $durationMinutes = 30, bool $includeInstallmentFee = false, ?int $lessonCount = null, ?int $locationId = null): void {
        self::assertAdmin($ctx);
        $semester = SemesterManagement::find($semesterId);
        if (!$semester) {
            throw new NotFoundException('Semester not found.');
        }
        $rate = self::lessonRateFor($semester, $studentUserId, $locationId);
        $charges = self::confirmationChargeAmounts($semester, $durationMinutes, $lessonCount, $rate);
        if ($includeInstallmentFee) {
            $charges['installment_plan_fee'] = [SemesterManagement::installmentPlanFeeCents($semester), 'Installment plan fee'];
        }
        foreach ($charges as $entryType => [$amountCents, $description]) {
            if ($amountCents <= 0) {
                continue;
            }
            // Skip only while a live (not fully reversed) debit of this type
            // exists — so re-confirming after a reversal re-posts the charge.
            if (self::liveDebitCents($studentUserId, $semesterId, $entryType) > 0) {
                continue;
            }
            // The registration fee and the installment plan fee are each one
            // per family per semester.
            if (in_array($entryType, self::ONCE_PER_FAMILY, true) && self::siblingCarriesFee($studentUserId, $semesterId, $entryType)) {
                continue;
            }
            self::insertEntry($ctx, $studentUserId, date('Y-m-d'), 'debit', $entryType, $amountCents, $semesterId, $description);
        }
        self::applyParentCreditToStudent($ctx, $studentUserId, $semesterId);
        self::log($ctx, 'billing.confirmation_charges_posted', [
            'student_user_id' => $studentUserId, 'semester_id' => $semesterId,
            'include_installment_fee' => $includeInstallmentFee,
        ]);
    }

    /** The names of the lesson rates, as they appear on a ledger line. */
    public const RATE_LABELS = [
        'resident' => 'Bronx Resident',
        'nonresident' => 'Non-resident',
        'online' => 'Online',
    ];

    /**
     * Which lesson rate this student pays for a slot at this location:
     * 'online' at an online location, 'nonresident' when the family's
     * addresses are known and none is in the Bronx (Residency), otherwise
     * 'resident' — including when no address is on file, so a missing
     * address never raises a bill. Online and non-resident are the same
     * fees; a semester that sets none charges everyone 'resident'.
     */
    public static function lessonRateFor(array $semester, int $studentUserId, ?int $locationId = null): string {
        if (!SemesterManagement::hasNonresidentPricing($semester)) {
            return 'resident';
        }
        if ($locationId) {
            $st = self::pdo()->prepare('SELECT is_online FROM locations WHERE id = ?');
            $st->execute([$locationId]);
            if ((int)$st->fetchColumn() === 1) {
                return 'online';
            }
        }
        require_once __DIR__ . '/Residency.php';
        return Residency::studentIsBronxResident($studentUserId) === false ? 'nonresident' : 'resident';
    }

    /** The base confirmation charges (installment fee handled separately). */
    private static function confirmationChargeAmounts(array $semester, int $durationMinutes, ?int $lessonCount = null, string $rate = 'resident'): array {
        $lessonFee = SemesterManagement::lessonFeeCents($semester, $durationMinutes, $rate !== 'resident');
        // Say which price this is: the rate and the lesson length.
        $lessonLabel = 'Semester lessons, ' . self::RATE_LABELS[$rate] . ', ' . $durationMinutes . '-minutes';
        // Late start: the package price divided by the semester's lesson
        // count, times the lessons that remain. Registration and recital
        // fees are not prorated.
        $package = max(1, (int)($semester['lessons_per_semester'] ?? 15));
        if ($lessonCount !== null && $lessonCount < $package) {
            $lessonCount = max(0, $lessonCount);
            $lessonFee = (int)round($lessonFee * $lessonCount / $package);
            $lessonLabel .= ' (' . $lessonCount . ' of ' . $package . ', late start)';
        }
        return [
            'registration' => [SemesterManagement::registrationFeeCents($semester), 'Semester registration'],
            'lessons' => [$lessonFee, $lessonLabel],
            'recital_fee' => [SemesterManagement::recitalFeeCents($semester), 'Recital fee'],
        ];
    }

    /**
     * The line items that WOULD post if this student's reservation were
     * confirmed now — what the admin's confirmation dialog shows. Read-only.
     */
    public static function confirmationChargesPreview(int $studentUserId, int $semesterId, int $durationMinutes, ?int $lessonCount = null, ?int $locationId = null): array {
        $semester = SemesterManagement::find($semesterId);
        if (!$semester) {
            throw new NotFoundException('Semester not found.');
        }
        $lines = [];
        $total = 0;
        $rate = self::lessonRateFor($semester, $studentUserId, $locationId);
        foreach (self::confirmationChargeAmounts($semester, $durationMinutes, $lessonCount, $rate) as $entryType => [$amountCents, $description]) {
            if ($amountCents <= 0) {
                continue;
            }
            $willPost = self::liveDebitCents($studentUserId, $semesterId, $entryType) <= 0;
            $skipReason = $willPost ? null : 'already charged this semester';
            if ($willPost && $entryType === 'registration' && self::siblingCarriesFee($studentUserId, $semesterId, 'registration')) {
                $willPost = false;
                $skipReason = 'one per family — already charged to a sibling this semester';
            }
            $lines[] = [
                'entry_type' => $entryType,
                'description' => $description,
                'amount_cents' => $amountCents,
                'will_post' => $willPost,
                'skip_reason' => $skipReason,
            ];
            if ($willPost) {
                $total += $amountCents;
            }
        }
        $feeCents = SemesterManagement::installmentPlanFeeCents($semester);
        return [
            'lines' => $lines,
            'total_cents' => $total,
            'installment_fee_cents' => $feeCents,
            // Not offered once the family has it: on this student, or on a sibling.
            'installment_available' => $feeCents > 0
                && self::liveDebitCents($studentUserId, $semesterId, 'installment_plan_fee') <= 0
                && !self::siblingCarriesFee($studentUserId, $semesterId, 'installment_plan_fee'),
            // The family chose the plan when registering: the dialog ticks the box.
            'installment_default' => self::familyOnInstallmentPlan($studentUserId, $semesterId),
            // What a confirmation would leave for the second installment (see installmentHoldbackCents).
            'installment_holdback_lessons_cents' => (int)(array_values(array_filter(
                $lines, fn($line) => $line['entry_type'] === 'lessons' && $line['will_post']
            ))[0]['amount_cents'] ?? 0),
            'installment_note' => SemesterManagement::installmentFeeNotice($semester),
        ];
    }

    /**
     * What un-confirming (or deleting) a confirmed reservation would reverse —
     * or why nothing will be. Read-only; mirrors the guards in
     * reverseSemesterConfirmationCharges. $excludingReservationId is the
     * reservation about to be unconfirmed: the preview runs before the status
     * flips, so it must not count as "another confirmed reservation".
     */
    public static function reversalPreview(int $studentUserId, int $semesterId, ?int $excludingReservationId = null): array {
        $blockedReason = null;
        if (self::studentHasOccurredLessonInSemester($studentUserId, $semesterId)) {
            $blockedReason = 'the student has already had a lesson this semester';
        } elseif (self::studentHasConfirmedReservationInSemester($studentUserId, $semesterId, $excludingReservationId)) {
            $blockedReason = 'the student holds another confirmed reservation this semester';
        }
        $lines = [];
        $total = 0;
        foreach (self::CONFIRMATION_CHARGES as $entryType) {
            $remaining = self::liveDebitCents($studentUserId, $semesterId, $entryType);
            if ($remaining <= 0) {
                continue;
            }
            $lines[] = ['entry_type' => $entryType, 'amount_cents' => $remaining];
            $total += $remaining;
        }
        return [
            'will_reverse' => $blockedReason === null && $total > 0,
            'blocked_reason' => $blockedReason,
            'lines' => $lines,
            'total_cents' => $total,
        ];
    }

    /**
     * The daily installment-fee sweep. For every semester in progress past its
     * first day, post the installment plan fee to each confirmed student who
     * (a) still owes part of that semester's balance (credit rolled forward
     * from earlier terms counts as payment) and (b) has not already been
     * charged the fee. Idempotent: the live-debit check makes a second run on
     * the same day (or any later day) post nothing new.
     *
     * $ctx null = system run (the daily cron): entries carry a NULL
     * created_by_user_id and the activity log records a system action, the
     * same way Stripe webhook writes do.
     *
     * Returns ['applied' => rows, 'skipped' => int, 'semesters' => int];
     * each applied row: student_user_id, student_name, semester_id,
     * semester_label, amount_cents.
     */
    public static function applyAutomaticInstallmentFees(?UserContext $ctx, ?string $today = null, bool $dryRun = false): array {
        if ($ctx !== null) {
            self::assertAdmin($ctx);
        }
        $today = $today !== null ? self::normalizeDate($today) : date('Y-m-d');

        // In progress and at least the second day: start_date < today <= end_date.
        $st = self::pdo()->prepare('SELECT * FROM semesters WHERE start_date < ? AND end_date >= ?');
        $st->execute([$today, $today]);
        $semesters = $st->fetchAll();

        $applied = [];
        $skipped = 0;
        $semestersSwept = 0;
        foreach ($semesters as $semester) {
            $feeCents = SemesterManagement::installmentPlanFeeCents($semester);
            if ($feeCents <= 0) {
                continue;
            }
            $semestersSwept++;
            $semesterId = (int)$semester['id'];

            $st = self::pdo()->prepare(
                "SELECT DISTINCT r.student_user_id, u.first_name, u.last_name
                 FROM semester_lesson_reservations r
                 JOIN users u ON u.id = r.student_user_id
                 WHERE r.semester_id = ? AND r.status = 'confirmed'"
            );
            $st->execute([$semesterId]);
            foreach ($st->fetchAll() as $student) {
                $studentUserId = (int)$student['student_user_id'];
                if (self::liveDebitCents($studentUserId, $semesterId, 'installment_plan_fee') > 0
                    || self::siblingCarriesFee($studentUserId, $semesterId, 'installment_plan_fee')) {
                    $skipped++; // one installment fee per family per semester
                    continue;
                }
                $unpaid = false;
                foreach (self::semesterBalancesForStudent($studentUserId, $today) as $row) {
                    if ($row['semester_id'] === $semesterId && $row['balance_cents'] > 0) {
                        $unpaid = true;
                        break;
                    }
                }
                if (!$unpaid) {
                    $skipped++;
                    continue;
                }
                if (!$dryRun) {
                    self::insertEntry(
                        $ctx, $studentUserId, $today, 'debit', 'installment_plan_fee',
                        $feeCents, $semesterId, 'Installment plan fee'
                    );
                    self::applyParentCreditToStudent($ctx, $studentUserId, $semesterId);
                    self::log($ctx, 'billing.installment_fee_auto_applied', [
                        'student_user_id' => $studentUserId, 'semester_id' => $semesterId,
                        'amount_cents' => $feeCents,
                    ]);
                }
                $applied[] = [
                    'student_user_id' => $studentUserId,
                    'student_name' => trim((string)$student['first_name'] . ' ' . (string)$student['last_name']),
                    'semester_id' => $semesterId,
                    'semester_label' => SemesterManagement::label($semester),
                    'amount_cents' => $feeCents,
                ];
            }
        }
        if (!$dryRun && $applied) {
            self::log($ctx, 'billing.installment_fee_run', [
                'date' => $today, 'applied' => count($applied), 'skipped' => $skipped,
            ]);
        }
        return ['applied' => $applied, 'skipped' => $skipped, 'semesters' => $semestersSwept];
    }

    /**
     * Undo the auto-posted confirmation charges when a reservation is
     * unconfirmed — but only when the student has had no lessons yet this
     * semester and holds no other confirmed reservation in it. The reversal
     * posts offsetting credits of entry_type 'other' (the debits stay for the
     * audit trail). In any other situation nothing is posted: the admin makes
     * a custom adjustment.
     */
    public static function reverseSemesterConfirmationCharges(?UserContext $ctx, int $studentUserId, int $semesterId): bool {
        self::assertAdmin($ctx);

        if (self::studentHasOccurredLessonInSemester($studentUserId, $semesterId)) {
            return false;
        }
        if (self::studentHasConfirmedReservationInSemester($studentUserId, $semesterId)) {
            return false;
        }

        $reversed = false;
        foreach (self::CONFIRMATION_CHARGES as $entryType) {
            $remaining = self::liveDebitCents($studentUserId, $semesterId, $entryType);
            if ($remaining <= 0) {
                continue;
            }
            self::insertEntry(
                $ctx, $studentUserId, date('Y-m-d'), 'credit', 'other', $remaining, $semesterId,
                'Reversal: ' . str_replace('_', ' ', $entryType) . ' (registration unconfirmed)'
            );
            $reversed = true;
        }
        if ($reversed) {
            self::log($ctx, 'billing.confirmation_charges_reversed', [
                'student_user_id' => $studentUserId, 'semester_id' => $semesterId,
            ]);
        }
        return $reversed;
    }

    // ── Duration-change accounting ────────────────────────────────────────

    /**
     * Calculate lessons used and remaining for a reservation duration change.
     *
     * Returns: ['lessons_total', 'lessons_used', 'lessons_remaining']
     *   - lessons_total: count of all lessons generated for this reservation
     *   - lessons_used: lessons_total - lessons_remaining
     *   - lessons_remaining: count of future lessons (not yet occurred or cancelled)
     *
     * Cancelled lessons are counted as "used" for the purposes of this calculation
     * (since the student was still charged for them).
     */
    public static function lessonsUsedAndRemaining(int $reservationId, int $semesterId): array {
        // Total lessons created for this reservation
        $st = self::pdo()->prepare(
            "SELECT COUNT(*) FROM lessons
             WHERE semester_lesson_reservation_id = ? AND lesson_number > 0"
        );
        $st->execute([$reservationId]);
        $lessonsTotal = (int)$st->fetchColumn();

        // Remaining lessons: not yet occurred (attended IS NULL or 0) and not cancelled
        $st = self::pdo()->prepare(
            "SELECT COUNT(*) FROM lessons
             WHERE semester_lesson_reservation_id = ? AND lesson_number > 0
               AND cancelled_at IS NULL
               AND (attended IS NULL OR attended = 0)"
        );
        $st->execute([$reservationId]);
        $lessonsRemaining = (int)$st->fetchColumn();

        $lessonsUsed = $lessonsTotal - $lessonsRemaining;
        return [
            'lessons_total' => $lessonsTotal,
            'lessons_used' => max(0, $lessonsUsed),
            'lessons_remaining' => $lessonsRemaining,
        ];
    }

    /**
     * Calculate the default refund and new charge for a duration change.
     *
     * The semester's lesson fee is priced for a full "lessons_per_semester" package,
     * but only some lessons may have been generated for this specific reservation.
     * We calculate per-lesson cost using lessons_per_semester (for consistency with
     * the original charge), but track used/remaining against actual lessons generated.
     *
     * Returns: [
     *   'lessons_total', 'lessons_used', 'lessons_remaining',
     *   'lessons_per_semester',
     *   'original_fee_cents', 'amount_spent_cents', 'refund_cents',
     *   'new_fee_cents', 'new_charge_cents'
     * ]
     *
     * Refund = (original payment) - (original fee per lesson × lessons used)
     * New charge = (new fee per lesson) × lessons remaining
     */
    public static function durationChangeLedgerCalculation(
        int $reservationId,
        int $semesterId,
        int $originalDurationMinutes,
        int $newDurationMinutes
    ): array {
        $semester = SemesterManagement::find($semesterId);
        if (!$semester) {
            throw new NotFoundException('Semester not found.');
        }

        $lessons = self::lessonsUsedAndRemaining($reservationId, $semesterId);
        $lessonsTotal = $lessons['lessons_total'];
        $lessonsUsed = $lessons['lessons_used'];
        $lessonsRemaining = $lessons['lessons_remaining'];
        $lessonsPerSemester = SemesterManagement::lessonsPerSemester($semester);

        // The same rate the confirmation charge used: this student, this slot's location.
        $st = self::pdo()->prepare('SELECT student_user_id, location_id FROM semester_lesson_reservations WHERE id = ?');
        $st->execute([$reservationId]);
        $reservation = $st->fetch() ?: [];
        $nonresident = $reservation && self::lessonRateFor(
            $semester, (int)$reservation['student_user_id'], (int)$reservation['location_id']
        ) !== 'resident';

        // Original fee for the full semester at original duration
        $originalFeeCents = SemesterManagement::lessonFeeCents($semester, $originalDurationMinutes, $nonresident);

        // Fee per lesson based on the semester's lessons_per_semester (for consistent accounting)
        $feePerLesson = $lessonsPerSemester > 0 ? intdiv($originalFeeCents, $lessonsPerSemester) : 0;
        $amountSpentCents = $feePerLesson * $lessonsUsed;

        // Refund = original payment - amount spent
        $refundCents = max(0, $originalFeeCents - $amountSpentCents);

        // New fee for the full semester at new duration
        $newFeeCents = SemesterManagement::lessonFeeCents($semester, $newDurationMinutes, $nonresident);

        // New charge = fee per lesson (at new rate) × lessons remaining
        $newFeePerLesson = $lessonsPerSemester > 0 ? intdiv($newFeeCents, $lessonsPerSemester) : 0;
        $newChargeCents = $newFeePerLesson * $lessonsRemaining;

        return [
            'lessons_total' => $lessonsTotal,
            'lessons_used' => $lessonsUsed,
            'lessons_remaining' => $lessonsRemaining,
            'lessons_per_semester' => $lessonsPerSemester,
            'original_fee_cents' => $originalFeeCents,
            'amount_spent_cents' => $amountSpentCents,
            'refund_cents' => $refundCents,
            'new_fee_cents' => $newFeeCents,
            'new_charge_cents' => $newChargeCents,
        ];
    }

    /**
     * Post the ledger entries for a reservation duration change.
     * Creates a credit for the refund and a debit for the new charge.
     *
     * Returns: [refund_entry_id, new_charge_entry_id]
     */
    public static function postDurationChangeEntries(
        ?UserContext $ctx,
        int $studentUserId,
        int $semesterId,
        int $refundCents,
        int $newChargeCents,
        int $originalDurationMinutes,
        int $newDurationMinutes
    ): array {
        self::assertAdmin($ctx);

        $refundId = null;
        $chargeId = null;

        if ($refundCents > 0) {
            $refundId = self::insertEntry(
                $ctx, $studentUserId, date('Y-m-d'), 'credit', 'other',
                $refundCents, $semesterId,
                "Duration change refund: {$originalDurationMinutes}→{$newDurationMinutes} min"
            );
        }

        if ($newChargeCents > 0) {
            $chargeId = self::insertEntry(
                $ctx, $studentUserId, date('Y-m-d'), 'debit', 'lessons',
                $newChargeCents, $semesterId,
                "Duration change charge: {$originalDurationMinutes}→{$newDurationMinutes} min"
            );
        }

        if ($chargeId) {
            self::applyParentCreditToStudent($ctx, $studentUserId, $semesterId);
        }
        if ($refundId || $chargeId) {
            self::log($ctx, 'billing.duration_change_posted', [
                'student_user_id' => $studentUserId,
                'semester_id' => $semesterId,
                'original_duration_minutes' => $originalDurationMinutes,
                'new_duration_minutes' => $newDurationMinutes,
                'refund_cents' => $refundCents,
                'new_charge_cents' => $newChargeCents,
            ]);
        }

        return [$refundId, $chargeId];
    }

    // ── Parent credit ──────────────────────────────────────────────────────
    //
    // Money a parent has paid that is not set against any one child's
    // charges (parent_credit_entries: credits add to it, debits are credit
    // used). It exists so a family payment made before every child has a
    // confirmed slot is not parked on one child's ledger, where a sibling
    // could never use it. Whenever a child is charged, what they then owe is
    // drawn from their parents' credit — after the child's own credit, which
    // is already in their balance.

    /** A parent's unused credit, in cents (never negative in practice). */
    public static function parentCreditBalanceCents(int $parentUserId): int {
        $st = self::pdo()->prepare(
            "SELECT COALESCE(SUM(IF(accounting_type='credit', 1, -1) * CAST(amount_cents AS SIGNED)), 0)
             FROM parent_credit_entries WHERE parent_user_id = ?"
        );
        $st->execute([$parentUserId]);
        return (int)$st->fetchColumn();
    }

    /** The parent credit's own history, oldest first, with the child each use paid for. */
    public static function parentCreditEntries(int $parentUserId): array {
        $st = self::pdo()->prepare(
            'SELECT pce.*, su.first_name AS student_first_name, su.last_name AS student_last_name,
                    cu.first_name AS created_by_first_name, cu.last_name AS created_by_last_name,
                    s.season, s.year
             FROM parent_credit_entries pce
             LEFT JOIN users su ON su.id = pce.applied_to_student_user_id
             LEFT JOIN users cu ON cu.id = pce.created_by_user_id
             LEFT JOIN semesters s ON s.id = pce.semester_id
             WHERE pce.parent_user_id = ?
             ORDER BY pce.entry_date, pce.id'
        );
        $st->execute([$parentUserId]);
        return $st->fetchAll();
    }

    /**
     * Add to a parent's credit. With a Stripe reference it is idempotent
     * (one row per payment per parent); returns false when that payment was
     * already recorded. $ctx may be null (webhook).
     */
    public static function addParentCredit(
        ?UserContext $ctx, int $parentUserId, int $amountCents, string $description,
        ?int $semesterId = null, ?string $stripeReference = null, ?string $paymentIntentId = null
    ): bool {
        self::assertPositive($amountCents);
        $st = self::pdo()->prepare(
            "INSERT IGNORE INTO parent_credit_entries
               (parent_user_id, entry_date, accounting_type, amount_cents, semester_id, description,
                stripe_checkout_session_id, stripe_payment_intent_id, created_by_user_id)
             VALUES (?,?,'credit',?,?,?,?,?,?)"
        );
        $st->execute([
            $parentUserId, date('Y-m-d'), $amountCents, $semesterId, $description,
            $stripeReference !== null && trim($stripeReference) !== '' ? $stripeReference : null,
            $paymentIntentId, $ctx?->id,
        ]);
        $recorded = $st->rowCount() > 0;
        if ($recorded) {
            self::log($ctx, 'billing.parent_credit_added', [
                'parent_user_id' => $parentUserId, 'amount_cents' => $amountCents,
            ]);
        }
        return $recorded;
    }

    /** The credit this student's parents hold between them, in cents. */
    public static function parentCreditAvailableForStudent(int $studentUserId): int {
        $total = 0;
        foreach (self::parentIdsOfStudent($studentUserId) as $parentUserId) {
            $total += max(0, self::parentCreditBalanceCents($parentUserId));
        }
        return $total;
    }

    /**
     * Pay what this student now owes out of their parents' credit. Called
     * after charges post. Each use is two rows that explain each other: a
     * payment line on the student's ledger ("Paid from parent credit"), and
     * a debit on the parent's credit pointing at it. Returns the cents used.
     */
    public static function applyParentCreditToStudent(?UserContext $ctx, int $studentUserId, ?int $semesterId = null): int {
        // On the installment plan the second half of the tuition is left
        // owing; the family's credit is kept for a sibling's first installment.
        $owed = self::balanceForStudentCents($studentUserId)
            - self::installmentHoldbackCents($studentUserId, $semesterId);
        $used = 0;
        foreach (self::parentIdsOfStudent($studentUserId) as $parentUserId) {
            if ($owed <= 0) {
                break;
            }
            $take = min($owed, self::parentCreditBalanceCents($parentUserId));
            if ($take <= 0) {
                continue;
            }
            self::transferParentCredit($ctx, $parentUserId, $studentUserId, $take, $semesterId);
            $owed -= $take;
            $used += $take;
        }
        return $used;
    }

    /**
     * A parent chooses to put their credit toward one child's balance (the
     * "Use my credit" step on the parent's Billing page). Unlike the
     * automatic draw at charge time, this is the parent's own decision, so
     * it may pay the whole balance — including the half of an installment
     * plan's tuition that is not due yet. It uses as much of the credit as
     * the child owes, credited to the oldest term owing. Returns the cents
     * applied. $ctx is the parent (or an admin).
     */
    public static function applyParentCreditByChoice(?UserContext $ctx, int $parentUserId, int $studentUserId): int {
        if (!$ctx || (!$ctx->admin && $ctx->id !== $parentUserId)) {
            throw new ForbiddenException('Not allowed');
        }
        if (!in_array($parentUserId, self::parentIdsOfStudent($studentUserId), true)) {
            throw new InvalidArgumentException('That student is not on your account.');
        }
        $take = min(self::balanceForStudentCents($studentUserId), self::parentCreditBalanceCents($parentUserId));
        if ($take <= 0) {
            throw new InvalidArgumentException('There is no credit to apply, or nothing is owed.');
        }
        self::transferParentCredit(
            $ctx, $parentUserId, $studentUserId, $take, self::oldestOwedSemesterIdForStudent($studentUserId)
        );
        return $take;
    }

    /**
     * Move $cents of a parent's credit onto a child's ledger as a payment:
     * the two rows that explain each other (see applyParentCreditToStudent).
     */
    private static function transferParentCredit(?UserContext $ctx, int $parentUserId, int $studentUserId, int $cents, ?int $semesterId): void {
        $st = self::pdo()->prepare('SELECT first_name, last_name FROM users WHERE id = ?');
        $st->execute([$parentUserId]);
        $parent = $st->fetch() ?: [];
        $parentName = trim(($parent['first_name'] ?? '') . ' ' . ($parent['last_name'] ?? ''));
        $st->execute([$studentUserId]);
        $student = $st->fetch() ?: [];
        $studentName = trim(($student['first_name'] ?? '') . ' ' . ($student['last_name'] ?? ''));

        $pdo = self::pdo();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $ledgerEntryId = self::insertEntry(
                $ctx, $studentUserId, date('Y-m-d'), 'credit', 'payment', $cents, $semesterId,
                'Paid from parent credit' . ($parentName !== '' ? ' (' . $parentName . ')' : '')
            );
            $pdo->prepare(
                "INSERT INTO parent_credit_entries
                   (parent_user_id, entry_date, accounting_type, amount_cents, semester_id, description,
                    applied_to_student_user_id, ledger_entry_id, created_by_user_id)
                 VALUES (?,?,'debit',?,?,?,?,?,?)"
            )->execute([
                $parentUserId, date('Y-m-d'), $cents, $semesterId,
                'Used for ' . ($studentName !== '' ? $studentName . "'s" : 'a child\'s') . ' charges',
                $studentUserId, $ledgerEntryId, $ctx?->id,
            ]);
            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $pdo->rollBack();
            }
            throw $e;
        }
        self::log($ctx, 'billing.parent_credit_applied', [
            'parent_user_id' => $parentUserId, 'student_user_id' => $studentUserId, 'amount_cents' => $cents,
        ]);
    }

    /**
     * The parents a student's credit can be moved to: those with at least
     * one OTHER child. For an only child the move would achieve nothing —
     * the credit is already where the family's only charges will land.
     * Returns [['id' => int, 'name' => string], ...].
     */
    public static function parentsForCreditMove(int $studentUserId): array {
        $st = self::pdo()->prepare(
            'SELECT p.id, p.first_name, p.last_name
             FROM parenthood ph
             JOIN users p ON p.id = ph.parent_user_id AND p.is_deleted = 0
             WHERE ph.child_user_id = ?
               AND (SELECT COUNT(*) FROM parenthood sib WHERE sib.parent_user_id = ph.parent_user_id) > 1
             ORDER BY p.first_name, p.last_name, p.id'
        );
        $st->execute([$studentUserId]);
        return array_map(
            fn($row) => ['id' => (int)$row['id'], 'name' => trim($row['first_name'] . ' ' . $row['last_name'])],
            $st->fetchAll()
        );
    }

    /**
     * Move some or all of a student's credit to a parent's credit, so a
     * sibling's charges can use it. Two rows that explain each other, the
     * mirror of applyParentCreditToStudent: the student's ledger gets a
     * payment line going the other way ("Moved to parent credit"), which
     * lowers what the student has paid rather than inventing a charge; the
     * parent credit gets the matching addition, pointing at it.
     */
    public static function moveStudentCreditToParent(?UserContext $ctx, int $studentUserId, int $parentUserId, int $amountCents, string $note = ''): void {
        self::assertAdmin($ctx);
        self::assertPositive($amountCents);
        $parent = null;
        foreach (self::parentsForCreditMove($studentUserId) as $candidate) {
            if ($candidate['id'] === $parentUserId) {
                $parent = $candidate;
            }
        }
        if ($parent === null) {
            throw new InvalidArgumentException('Credit can only be moved to a parent of this student who has another child.');
        }
        $credit = -self::balanceForStudentCents($studentUserId);
        if ($amountCents > $credit) {
            throw new InvalidArgumentException($credit > 0
                ? 'This student only has ' . self::formatCents($credit) . ' of credit to move.'
                : 'This student has no credit to move.');
        }
        $st = self::pdo()->prepare('SELECT first_name, last_name FROM users WHERE id = ?');
        $st->execute([$studentUserId]);
        $student = $st->fetch() ?: [];
        $studentName = trim(($student['first_name'] ?? '') . ' ' . ($student['last_name'] ?? ''));
        $note = trim($note) !== '' ? ' — ' . trim($note) : '';

        $pdo = self::pdo();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $ledgerEntryId = self::insertEntry(
                $ctx, $studentUserId, date('Y-m-d'), 'debit', 'payment', $amountCents, null,
                'Moved to parent credit (' . $parent['name'] . ')' . $note
            );
            $pdo->prepare(
                "INSERT INTO parent_credit_entries
                   (parent_user_id, entry_date, accounting_type, amount_cents, description,
                    applied_to_student_user_id, ledger_entry_id, created_by_user_id)
                 VALUES (?,?,'credit',?,?,?,?,?)"
            )->execute([
                $parentUserId, date('Y-m-d'), $amountCents,
                'Moved from ' . ($studentName !== '' ? $studentName . "'s" : 'a child\'s') . ' account' . $note,
                $studentUserId, $ledgerEntryId, $ctx?->id,
            ]);
            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $pdo->rollBack();
            }
            throw $e;
        }
        self::log($ctx, 'billing.student_credit_moved_to_parent', [
            'student_user_id' => $studentUserId, 'parent_user_id' => $parentUserId, 'amount_cents' => $amountCents,
        ]);
    }

    /** Has this Stripe payment already been recorded on any student ledger or parent credit? */
    public static function stripeReferenceRecorded(string $reference): bool {
        if (trim($reference) === '') {
            return false;
        }
        foreach (['ledger_entries', 'parent_credit_entries'] as $table) {
            $st = self::pdo()->prepare("SELECT COUNT(*) FROM $table WHERE stripe_checkout_session_id = ?");
            $st->execute([$reference]);
            if ((int)$st->fetchColumn() > 0) {
                return true;
            }
        }
        return false;
    }

    private static function parentIdsOfStudent(int $studentUserId): array {
        $st = self::pdo()->prepare(
            'SELECT ph.parent_user_id FROM parenthood ph
             JOIN users u ON u.id = ph.parent_user_id
             WHERE ph.child_user_id = ? ORDER BY ph.parent_user_id'
        );
        $st->execute([$studentUserId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    // ── Manual entries ─────────────────────────────────────────────────────

    /** Record a payment taken outside Stripe (check, cash, Zelle, ...). */
    public static function recordManualPayment(?UserContext $ctx, int $studentUserId, int $amountCents, string $date, ?int $semesterId, string $description): int {
        self::assertAdmin($ctx);
        self::assertPositive($amountCents);
        $id = self::insertEntry($ctx, $studentUserId, self::normalizeDate($date), 'credit', 'payment', $amountCents, $semesterId, $description);
        self::log($ctx, 'billing.manual_payment', ['student_user_id' => $studentUserId, 'amount_cents' => $amountCents]);
        return $id;
    }

    public static function applyScholarship(?UserContext $ctx, int $studentUserId, ?int $semesterId, int $amountCents, string $description): int {
        self::assertAdmin($ctx);
        self::assertPositive($amountCents);
        $id = self::insertEntry($ctx, $studentUserId, date('Y-m-d'), 'credit', 'scholarship_application', $amountCents, $semesterId, $description);
        self::log($ctx, 'billing.scholarship_applied', ['student_user_id' => $studentUserId, 'amount_cents' => $amountCents]);
        return $id;
    }

    /** A custom debit or credit ("other" by default) an admin explains via description. */
    public static function addCustomEntry(?UserContext $ctx, int $studentUserId, string $accountingType, int $amountCents, ?int $semesterId, string $description, string $entryType = 'other'): int {
        self::assertAdmin($ctx);
        self::assertPositive($amountCents);
        if (!in_array($accountingType, ['debit', 'credit'], true)) {
            throw new InvalidArgumentException('Accounting type must be debit or credit.');
        }
        if (!in_array($entryType, self::ENTRY_TYPES, true)) {
            throw new InvalidArgumentException('Unknown entry type.');
        }
        if (trim($description) === '') {
            throw new InvalidArgumentException('A description is required for custom ledger entries.');
        }
        $id = self::insertEntry($ctx, $studentUserId, date('Y-m-d'), $accountingType, $entryType, $amountCents, $semesterId, $description);
        if ($accountingType === 'debit') {
            self::applyParentCreditToStudent($ctx, $studentUserId, $semesterId);
        }
        self::log($ctx, 'billing.custom_entry', [
            'student_user_id' => $studentUserId, 'accounting_type' => $accountingType, 'amount_cents' => $amountCents,
        ]);
        return $id;
    }

    /**
     * Record a completed Stripe Checkout payment as a credit. Idempotent via
     * the (stripe_checkout_session_id, for_student_user_id) unique key, so
     * the webhook and the success-redirect fallback can race harmlessly.
     * Returns false when this session's payment for this student was already
     * recorded. $ctx is null for webhook-recorded payments.
     */
    public static function recordStripePayment(int $studentUserId, int $amountCents, string $checkoutSessionId, ?string $paymentIntentId, ?int $semesterId): bool {
        self::assertPositive($amountCents);
        if (trim($checkoutSessionId) === '') {
            throw new InvalidArgumentException('A Stripe checkout session id is required.');
        }
        $st = self::pdo()->prepare(
            'INSERT IGNORE INTO ledger_entries
               (for_student_user_id, entry_date, accounting_type, entry_type, amount_cents, semester_id,
                description, stripe_checkout_session_id, stripe_payment_intent_id, created_by_user_id)
             VALUES (?,?,?,?,?,?,?,?,?,NULL)'
        );
        $st->execute([
            $studentUserId, date('Y-m-d'), 'credit', 'payment', $amountCents, $semesterId,
            'Online payment (Stripe)', $checkoutSessionId, $paymentIntentId,
        ]);
        $recorded = $st->rowCount() > 0;
        if ($recorded) {
            self::log(null, 'billing.stripe_payment_recorded', [
                'student_user_id' => $studentUserId,
                'amount_cents' => $amountCents,
                'checkout_session_id' => $checkoutSessionId,
            ]);
        }
        return $recorded;
    }

    /**
     * Record a completed PaymentIntent (the embedded card form on Balance &
     * Payments) as a credit. Idempotent via the (stripe_payment_intent_id,
     * for_student_user_id) unique key — the webhook and the browser's return
     * trip both try, and only the first one writes. Returns false when this
     * intent's payment for this student was already recorded.
     */
    public static function recordStripeIntentPayment(int $studentUserId, int $amountCents, string $paymentIntentId, ?int $semesterId, string $description = 'Online payment (Stripe)'): bool {
        self::assertPositive($amountCents);
        if (trim($paymentIntentId) === '') {
            throw new InvalidArgumentException('A Stripe payment intent id is required.');
        }
        $st = self::pdo()->prepare(
            'INSERT IGNORE INTO ledger_entries
               (for_student_user_id, entry_date, accounting_type, entry_type, amount_cents, semester_id,
                description, stripe_payment_intent_id, created_by_user_id)
             VALUES (?,?,?,?,?,?,?,?,NULL)'
        );
        $st->execute([
            $studentUserId, date('Y-m-d'), 'credit', 'payment', $amountCents, $semesterId,
            $description, $paymentIntentId,
        ]);
        $recorded = $st->rowCount() > 0;
        if ($recorded) {
            self::log(null, 'billing.stripe_payment_recorded', [
                'student_user_id' => $studentUserId,
                'amount_cents' => $amountCents,
                'payment_intent_id' => $paymentIntentId,
            ]);
        }
        return $recorded;
    }

    /**
     * One ledger row loaded from a CSV when the portal takes over an existing
     * roster: the charges a family already ran up and the payments they
     * already made, on the dates they actually happened. Unlike the other
     * writers here nothing is derived — the caller states the date, the side
     * of the ledger and the entry type — because this is history, not a
     * charge the portal is deciding to post.
     *
     * $fields: student_user_id, entry_date, accounting_type, entry_type,
     * amount_cents, semester_id (nullable), description.
     */
    public static function importEntry(?UserContext $ctx, array $fields): int {
        self::assertAdmin($ctx);
        $amountCents = (int)($fields['amount_cents'] ?? 0);
        self::assertPositive($amountCents);

        $accountingType = (string)($fields['accounting_type'] ?? '');
        if (!in_array($accountingType, ['debit', 'credit'], true)) {
            throw new InvalidArgumentException('Accounting type must be debit or credit.');
        }
        $entryType = (string)($fields['entry_type'] ?? '');
        if (!in_array($entryType, self::ENTRY_TYPES, true)) {
            throw new InvalidArgumentException('Unknown entry type.');
        }
        $studentUserId = (int)($fields['student_user_id'] ?? 0);
        if ($studentUserId <= 0) {
            throw new InvalidArgumentException('A student is required.');
        }
        $semesterId = isset($fields['semester_id']) ? (int)$fields['semester_id'] : null;

        $id = self::insertEntry(
            $ctx,
            $studentUserId,
            self::normalizeDate((string)($fields['entry_date'] ?? '')),
            $accountingType,
            $entryType,
            $amountCents,
            $semesterId !== null && $semesterId > 0 ? $semesterId : null,
            (string)($fields['description'] ?? '')
        );
        self::log($ctx, 'billing.entry_imported', [
            'student_user_id' => $studentUserId, 'entry_type' => $entryType,
            'accounting_type' => $accountingType, 'amount_cents' => $amountCents,
        ]);
        return $id;
    }

    /**
     * Is this exact row already on the ledger? Lets a re-run of the same
     * initialization file report "no change" instead of doubling everyone's
     * balance. $fields as for importEntry().
     */
    public static function entryExists(array $fields): bool {
        $semesterId = isset($fields['semester_id']) ? (int)$fields['semester_id'] : 0;
        $st = self::pdo()->prepare(
            'SELECT 1 FROM ledger_entries
             WHERE for_student_user_id=? AND entry_date=? AND accounting_type=? AND entry_type=?
               AND amount_cents=? AND ' . ($semesterId > 0 ? 'semester_id=?' : 'semester_id IS NULL') . '
             LIMIT 1'
        );
        $params = [
            (int)($fields['student_user_id'] ?? 0),
            self::normalizeDate((string)($fields['entry_date'] ?? '')),
            (string)($fields['accounting_type'] ?? ''),
            (string)($fields['entry_type'] ?? ''),
            (int)($fields['amount_cents'] ?? 0),
        ];
        if ($semesterId > 0) {
            $params[] = $semesterId;
        }
        $st->execute($params);
        return (bool)$st->fetchColumn();
    }

    /** "$1,234.56", "1234.56", "1234" -> cents. Null when it isn't money. */
    public static function parseAmountCents(string $amount): ?int {
        $amount = trim($amount);
        if ($amount === '') {
            return null;
        }
        $negative = str_starts_with($amount, '-') || (str_starts_with($amount, '(') && str_ends_with($amount, ')'));
        $digits = preg_replace('/[^0-9.]/', '', $amount) ?? '';
        if ($digits === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $digits)) {
            return null;
        }
        $cents = (int)round(((float)$digits) * 100);
        return $negative ? -$cents : $cents;
    }

    // ── Balances ───────────────────────────────────────────────────────────

    /** All-time balance in cents: positive = the family owes money. */
    public static function balanceForStudentCents(int $studentUserId): int {
        $st = self::pdo()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN accounting_type='debit' THEN amount_cents ELSE -amount_cents END), 0)
             FROM ledger_entries WHERE for_student_user_id = ?"
        );
        $st->execute([$studentUserId]);
        return (int)$st->fetchColumn();
    }

    public static function balanceForStudentSemesterCents(int $studentUserId, int $semesterId): int {
        $st = self::pdo()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN accounting_type='debit' THEN amount_cents ELSE -amount_cents END), 0)
             FROM ledger_entries WHERE for_student_user_id = ? AND semester_id = ?"
        );
        $st->execute([$studentUserId, $semesterId]);
        return (int)$st->fetchColumn();
    }

    /**
     * Balance data for a set of students at once (one query — feeds the
     * Semester Schedule grid's color coding). Returns, per student id:
     *   ['semester_debit_cents', 'semester_credit_cents', 'total_balance_cents']
     * Students with no ledger rows are present with zeros.
     */
    public static function semesterBalancesByStudent(int $semesterId, array $studentUserIds): array {
        $out = [];
        foreach ($studentUserIds as $id) {
            $out[(int)$id] = ['semester_debit_cents' => 0, 'semester_credit_cents' => 0, 'total_balance_cents' => 0];
        }
        if (!$out) {
            return $out;
        }
        $ids = array_keys($out);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $st = self::pdo()->prepare(
            "SELECT for_student_user_id,
                    COALESCE(SUM(CASE WHEN semester_id = ? AND accounting_type='debit' THEN amount_cents ELSE 0 END), 0) AS semester_debit_cents,
                    COALESCE(SUM(CASE WHEN semester_id = ? AND accounting_type='credit' THEN amount_cents ELSE 0 END), 0) AS semester_credit_cents,
                    COALESCE(SUM(CASE WHEN accounting_type='debit' THEN amount_cents ELSE -amount_cents END), 0) AS total_balance_cents
             FROM ledger_entries
             WHERE for_student_user_id IN ($placeholders)
             GROUP BY for_student_user_id"
        );
        $st->execute(array_merge([$semesterId, $semesterId], $ids));
        foreach ($st->fetchAll() as $row) {
            $out[(int)$row['for_student_user_id']] = [
                'semester_debit_cents' => (int)$row['semester_debit_cents'],
                'semester_credit_cents' => (int)$row['semester_credit_cents'],
                'total_balance_cents' => (int)$row['total_balance_cents'],
            ];
        }
        return $out;
    }

    /** A parent's balance: the sum over their children's balances. */
    public static function balanceForParentCents(int $parentUserId): int {
        $st = self::pdo()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN le.accounting_type='debit' THEN le.amount_cents ELSE -le.amount_cents END), 0)
             FROM parenthood ph
             JOIN ledger_entries le ON le.for_student_user_id = ph.child_user_id
             WHERE ph.parent_user_id = ?"
        );
        $st->execute([$parentUserId]);
        return (int)$st->fetchColumn();
    }

    /** Per-child balances for a parent: [child_user_id => cents]. */
    public static function balancesForParentChildren(int $parentUserId): array {
        $st = self::pdo()->prepare(
            "SELECT ph.child_user_id,
                    COALESCE(SUM(CASE WHEN le.accounting_type='debit' THEN le.amount_cents ELSE -le.amount_cents END), 0) AS balance_cents
             FROM parenthood ph
             LEFT JOIN ledger_entries le ON le.for_student_user_id = ph.child_user_id
             WHERE ph.parent_user_id = ?
             GROUP BY ph.child_user_id"
        );
        $st->execute([$parentUserId]);
        $out = [];
        foreach ($st->fetchAll() as $row) {
            $out[(int)$row['child_user_id']] = (int)$row['balance_cents'];
        }
        return $out;
    }

    // ── Balances by semester, and whether they are behind ──────────────────

    /**
     * A student's balance broken out by the semester it belongs to, oldest
     * term first, with any entry that belongs to no term last. Only terms the
     * student has ledger entries in appear.
     *
     * A credit beyond what a term owes rolls forward to the next one, which is
     * how money is applied in practice: a family who overpays in the spring is
     * not shown a spring credit next to a fall bill. Each row carries what the
     * card and the Billing page need to explain itself:
     *
     *   semester_id, label, start_date, end_date,
     *   charged_cents — what the term costs: charges LESS every credit that
     *     is not a payment (reversals, scholarships, adjustments), so a charge
     *     that was reversed does not show as both a charge and a payment;
     *   paid_cents — money the family actually paid (entry type 'payment'),
     *     including credit rolled in from earlier terms;
     *   balance_cents (never negative — a surplus moves on),
     *   lessons_total, lessons_elapsed, behind, behind_reason,
     *   next_due — "Due by Jan 19, 2027" for a balance that is not late yet
     *     (see semesterNextDueLabel), null when paid or past due
     *
     * The trailing surplus, if any, is the family credit and is not a row.
     */
    public static function semesterBalancesForStudent(int $studentUserId, ?string $today = null): array {
        $st = self::pdo()->prepare(
            "SELECT le.semester_id, s.season, s.year, s.start_date, s.end_date,
                    s.second_installment_due_date, s.installment_plan_fee,
                    COALESCE(SUM(CASE WHEN le.entry_type <> 'payment'
                        THEN IF(le.accounting_type='debit', 1, -1) * CAST(le.amount_cents AS SIGNED) ELSE 0 END), 0) AS charged_cents,
                    COALESCE(SUM(CASE WHEN le.entry_type = 'payment'
                        THEN IF(le.accounting_type='credit', 1, -1) * CAST(le.amount_cents AS SIGNED) ELSE 0 END), 0) AS paid_cents,
                    COALESCE(SUM(CASE WHEN le.accounting_type='debit' AND le.entry_type='installment_plan_fee' THEN le.amount_cents ELSE 0 END), 0) AS installment_fee_cents
             FROM ledger_entries le
             LEFT JOIN semesters s ON s.id = le.semester_id
             WHERE le.for_student_user_id = ?
             GROUP BY le.semester_id, s.season, s.year, s.start_date, s.end_date,
                      s.second_installment_due_date, s.installment_plan_fee
             ORDER BY s.start_date IS NULL, s.start_date, le.semester_id"
        );
        $st->execute([$studentUserId]);

        $rows = [];
        $surplus = 0; // credit carried out of the terms already walked, in cents
        foreach ($st->fetchAll() as $row) {
            $semesterId = $row['semester_id'] !== null ? (int)$row['semester_id'] : null;
            $charged = (int)$row['charged_cents'];
            $paid = (int)$row['paid_cents'] + $surplus;
            $balance = $charged - $paid;
            if ($balance < 0) {
                $surplus = -$balance;
                // What is shown never goes below zero: a term whose credits
                // outweigh its charges reads as $0 charged, $0 paid.
                $charged = max(0, $charged);
                $paid = $charged;
                $balance = 0;
            } else {
                $surplus = 0;
            }

            // The installment plan is the family's: a sibling carrying the
            // (one per family) fee puts this student on the same schedule.
            $onPlan = (int)$row['installment_fee_cents'] > 0
                || ($balance > 0 && $semesterId !== null
                    && self::siblingCarriesFee($studentUserId, $semesterId, 'installment_plan_fee'));

            $counts = ($balance > 0 && $semesterId !== null)
                ? self::lessonCountsForStudentInSemester($studentUserId, $semesterId, $today)
                : ['total' => 0, 'elapsed' => 0];

            $behindReason = $row['start_date'] !== null
                ? self::semesterPaymentBehindReason(
                    $balance, $charged, $paid, (string)$row['start_date'],
                    $counts['elapsed'], $counts['total'],
                    $onPlan,
                    $row['second_installment_due_date'] !== null ? (string)$row['second_installment_due_date'] : null,
                    $today
                )
                : null;

            $rows[] = [
                'semester_id' => $semesterId,
                'label' => $semesterId !== null
                    ? ucfirst((string)$row['season']) . ' ' . (int)$row['year']
                    : 'Other charges',
                'start_date' => $row['start_date'] !== null ? (string)$row['start_date'] : null,
                'end_date' => $row['end_date'] !== null ? (string)$row['end_date'] : null,
                'second_installment_due_date' => $row['second_installment_due_date'] !== null
                    ? (string)$row['second_installment_due_date'] : null,
                'installment_plan_fee_cents' => (int)round((float)($row['installment_plan_fee'] ?? 0) * 100),
                'on_installment_plan' => $onPlan,
                'charged_cents' => $charged,
                'paid_cents' => $paid,
                'balance_cents' => $balance,
                'lessons_total' => $counts['total'],
                'lessons_elapsed' => $counts['elapsed'],
                'behind' => $behindReason !== null,
                'behind_reason' => $behindReason,
                'next_due' => $behindReason === null
                    ? self::semesterNextDueLabel(
                        $balance, $charged, $paid,
                        $row['start_date'] !== null ? (string)$row['start_date'] : null,
                        $counts['total'],
                        $onPlan,
                        $row['second_installment_due_date'] !== null ? (string)$row['second_installment_due_date'] : null
                    )
                    : null,
            ];
        }
        return $rows;
    }

    /**
     * What a child's card shows: the balance, and whether any part of it has
     * fallen behind the schedule families are asked to keep.
     *   ['balance_cents', 'due_cents', 'has_charges', 'behind', 'behind_labels',
     *    'behind_reasons', 'semesters']
     * balance_cents is the all-time balance (negative = credit); due_cents is
     * what is actually owed once credits have been applied forward.
     * behind_reasons: one ['label', 'reason'] per past-due term, so a page can
     * say which deadline was missed rather than just "past due".
     */
    public static function balanceSummaryForStudent(int $studentUserId, ?string $today = null): array {
        $semesters = self::semesterBalancesForStudent($studentUserId, $today);
        $due = 0;
        $charged = 0;
        $behindLabels = [];
        $behindReasons = [];
        foreach ($semesters as $row) {
            $due += $row['balance_cents'];
            $charged += $row['charged_cents'];
            if ($row['behind']) {
                $behindLabels[] = $row['label'];
                $behindReasons[] = ['label' => $row['label'], 'reason' => (string)$row['behind_reason']];
            }
        }
        return [
            'balance_cents' => self::balanceForStudentCents($studentUserId),
            'due_cents' => $due,
            // Has this student ever been charged anything (net of reversals)?
            // With nothing owed, that is the difference between "paid in
            // full" and simply "no balance due".
            'has_charges' => $charged > 0,
            'behind' => (bool)$behindLabels,
            'behind_labels' => $behindLabels,
            'behind_reasons' => $behindReasons,
            'semesters' => $semesters,
        ];
    }

    /**
     * Is an unpaid semester balance behind what the family was asked to pay,
     * and if so, which deadline did it miss? Null when it is not behind;
     * otherwise a sentence fragment naming the missed deadline, ready to
     * follow the term's label on the Billing page.
     *
     * The payment schedule:
     *   - half the term's charges are due two weeks before it starts;
     *   - the rest before the first lesson — unless the family is on the
     *     installment plan ($onInstallmentPlan: an installment plan fee on
     *     this term's ledger), which extends it to the semester's explicit
     *     second-installment due date ($secondInstallmentDueDate). Legacy
     *     semesters with no date fall back to the lesson before the term's
     *     half-way point (of 14 lessons, before the 6th).
     *
     * Pure on purpose — the caller supplies the term's totals and lesson
     * counts, so the rule can be read (and tested) on its own.
     */
    public static function semesterPaymentBehindReason(
        int $balanceCents,
        int $chargedCents,
        int $paidCents,
        string $semesterStartDate,
        int $lessonsElapsed,
        int $lessonsTotal,
        bool $onInstallmentPlan,
        ?string $secondInstallmentDueDate = null,
        ?string $today = null
    ): ?string {
        if ($balanceCents <= 0) {
            return null;
        }
        $todayTs = strtotime($today ?? date('Y-m-d'));
        $startTs = strtotime($semesterStartDate);
        if ($startTs === false || $todayTs === false) {
            return null;
        }
        // Still more than two weeks out: nothing is late yet.
        if ($startTs > $todayTs + 14 * 86400) {
            return null;
        }
        // Half the term should be paid for by now.
        if ($chargedCents > 0 && $paidCents * 2 < $chargedCents) {
            return 'half of the semester balance was due by '
                . date('M j, Y', $startTs - 14 * 86400) . ', two weeks before the semester start';
        }
        if (!$onInstallmentPlan) {
            // Without the installment plan, the full balance is due before
            // the first lesson.
            return $lessonsElapsed >= 1
                ? 'the full balance was due before the first lesson (accounts without an installment plan pay in full before lessons begin)'
                : null;
        }
        // On the installment plan: the rest by the semester's explicit
        // second-installment due date when one is set.
        if ($secondInstallmentDueDate !== null && $secondInstallmentDueDate !== '') {
            $dueTs = strtotime($secondInstallmentDueDate);
            if ($dueTs !== false) {
                return $todayTs > $dueTs
                    ? 'under the installment plan, the full balance was due by ' . date('M j, Y', $dueTs)
                    : null;
            }
        }
        // Legacy semesters (no explicit date): the rest by the lesson before
        // the half-way point.
        if ($lessonsTotal > 0 && $lessonsElapsed >= ($lessonsTotal / 2) - 1) {
            $dueBeforeLesson = (int)ceil(($lessonsTotal / 2) - 1);
            return $dueBeforeLesson >= 1
                ? 'under the installment plan, the full balance was due before the '
                    . self::ordinal($dueBeforeLesson) . ' lesson'
                : 'under the installment plan, the full balance was due before lessons began';
        }
        return null;
    }

    /**
     * For a balance that is NOT past due: when the next part of it is due, in
     * words — the forward-looking twin of semesterPaymentBehindReason(), on
     * the same schedule. Null when nothing is owed.
     *
     *   "Half ($232.50) due by Jan 19, 2027"   less than half paid so far
     *   "Due by Feb 2, 2027"                   the rest, by the first day of
     *                                          the semester (no installment plan)
     *   "Due by Apr 15, 2027"                  the rest, on the installment plan
     *   "Due now"                              a charge that belongs to no term
     */
    public static function semesterNextDueLabel(
        int $balanceCents,
        int $chargedCents,
        int $paidCents,
        ?string $semesterStartDate,
        int $lessonsTotal,
        bool $onInstallmentPlan,
        ?string $secondInstallmentDueDate = null
    ): ?string {
        if ($balanceCents <= 0) {
            return null;
        }
        $startTs = $semesterStartDate !== null ? strtotime($semesterStartDate) : false;
        if ($startTs === false) {
            return 'Due now';
        }
        if ($chargedCents > 0 && $paidCents * 2 < $chargedCents) {
            $halfOwed = intdiv($chargedCents + 1, 2) - $paidCents;
            return 'Half (' . self::formatCents($halfOwed) . ') due by ' . date('M j, Y', $startTs - 14 * 86400);
        }
        if (!$onInstallmentPlan) {
            return 'Due by ' . date('M j, Y', $startTs);
        }
        $dueTs = ($secondInstallmentDueDate !== null && $secondInstallmentDueDate !== '')
            ? strtotime($secondInstallmentDueDate) : false;
        if ($dueTs !== false) {
            return 'Due by ' . date('M j, Y', $dueTs);
        }
        $dueBeforeLesson = (int)ceil(($lessonsTotal / 2) - 1);
        return $dueBeforeLesson >= 1
            ? 'Due before the ' . self::ordinal($dueBeforeLesson) . ' lesson'
            : 'Due before lessons begin';
    }

    /**
     * Is an unpaid semester balance behind what the family was asked to pay?
     * The boolean face of semesterPaymentBehindReason(), on the installment
     * schedule (the more lenient of the two).
     */
    public static function isSemesterPaymentBehind(
        int $balanceCents,
        int $chargedCents,
        int $paidCents,
        string $semesterStartDate,
        int $lessonsElapsed,
        int $lessonsTotal,
        ?string $secondInstallmentDueDate = null,
        ?string $today = null
    ): bool {
        return self::semesterPaymentBehindReason(
            $balanceCents, $chargedCents, $paidCents, $semesterStartDate,
            $lessonsElapsed, $lessonsTotal, true, $secondInstallmentDueDate, $today
        ) !== null;
    }

    /** 1 → "1st", 2 → "2nd", 6 → "6th", 12 → "12th". */
    private static function ordinal(int $n): string {
        $mod100 = $n % 100;
        if ($mod100 >= 11 && $mod100 <= 13) {
            return $n . 'th';
        }
        return $n . ([1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th');
    }

    /**
     * The oldest term this student still owes for — where a payment should be
     * credited. Null when nothing is outstanding or the debt belongs to no
     * term.
     */
    public static function oldestOwedSemesterIdForStudent(int $studentUserId, ?string $today = null): ?int {
        foreach (self::semesterBalancesForStudent($studentUserId, $today) as $row) {
            if ($row['balance_cents'] > 0 && $row['semester_id'] !== null) {
                return $row['semester_id'];
            }
        }
        return null;
    }

    /**
     * What each of a parent's children still owes, the oldest debt first —
     * which is both the order a payment is applied in and the order the
     * Billing page reads in. Children who owe nothing are left out.
     *
     * Rows: student_user_id, first_name, last_name, due_cents,
     *       semester_id / semester_label (the oldest term still owed for,
     *       null when the debt belongs to no term).
     */
    public static function outstandingByChildForParent(int $parentUserId, ?string $today = null): array {
        $st = self::pdo()->prepare(
            'SELECT u.id, u.first_name, u.last_name
             FROM parenthood ph
             JOIN users u ON u.id = ph.child_user_id AND u.is_deleted = 0
             WHERE ph.parent_user_id = ?
             ORDER BY u.first_name, u.last_name, u.id'
        );
        $st->execute([$parentUserId]);

        $rows = [];
        foreach ($st->fetchAll() as $child) {
            $summary = self::balanceSummaryForStudent((int)$child['id'], $today);
            if ($summary['due_cents'] <= 0) {
                continue;
            }
            $oldest = null;
            foreach ($summary['semesters'] as $semesterRow) {
                if ($semesterRow['balance_cents'] > 0) {
                    $oldest = $semesterRow;
                    break;
                }
            }
            $rows[] = [
                'student_user_id' => (int)$child['id'],
                'first_name' => (string)$child['first_name'],
                'last_name' => (string)$child['last_name'],
                'due_cents' => $summary['due_cents'],
                'semester_id' => $oldest['semester_id'] ?? null,
                'semester_label' => $oldest['label'] ?? null,
                // Sort key only: a debt with no term is applied last.
                'oldest_start_date' => $oldest['start_date'] ?? '9999-12-31',
            ];
        }
        usort($rows, fn($a, $b) => [$a['oldest_start_date'], $a['first_name'], $a['student_user_id']]
                              <=> [$b['oldest_start_date'], $b['first_name'], $b['student_user_id']]);
        return $rows;
    }

    /**
     * Split one family payment across the children who owe, oldest debt first
     * (the caller's order), giving each no more than their balance. Pure.
     * Returns [studentUserId => cents], only the children who get something.
     */
    public static function allocatePaymentAcrossStudents(array $studentBalances, int $amountCents): array {
        $remaining = max(0, $amountCents);
        $allocation = [];
        foreach ($studentBalances as $studentUserId => $balanceCents) {
            if ($remaining <= 0) {
                break;
            }
            $share = min($remaining, max(0, (int)$balanceCents));
            if ($share > 0) {
                $allocation[(int)$studentUserId] = $share;
                $remaining -= $share;
            }
        }
        return $allocation;
    }

    /** The student's ledger line items (optionally one semester), oldest first. */
    public static function ledgerForStudent(int $studentUserId, ?int $semesterId = null): array {
        // created_by_*: who entered the line, for the admin's ledger view
        // (NULL for entries no person made, such as a Stripe webhook payment).
        $sql = 'SELECT le.*, s.season, s.year,
                       cu.first_name AS created_by_first_name, cu.last_name AS created_by_last_name
                FROM ledger_entries le
                LEFT JOIN semesters s ON s.id = le.semester_id
                LEFT JOIN users cu ON cu.id = le.created_by_user_id
                WHERE le.for_student_user_id = ?';
        $params = [$studentUserId];
        if ($semesterId !== null) {
            $sql .= ' AND le.semester_id = ?';
            $params[] = $semesterId;
        }
        $st = self::pdo()->prepare($sql . ' ORDER BY le.entry_date, le.id');
        $st->execute($params);
        return $st->fetchAll();
    }

    /** "$123.45" (negative balances render as "-$12.00"). */
    public static function formatCents(int $cents): string {
        $sign = $cents < 0 ? '-' : '';
        return $sign . '$' . number_format(abs($cents) / 100, 2);
    }

    // ── internals ─────────────────────────────────────────────────────────

    private static function sumCents(int $studentUserId, int $semesterId, string $accountingType, string $entryType): int {
        $st = self::pdo()->prepare(
            'SELECT COALESCE(SUM(amount_cents), 0) FROM ledger_entries
             WHERE for_student_user_id=? AND semester_id=? AND accounting_type=? AND entry_type=?'
        );
        $st->execute([$studentUserId, $semesterId, $accountingType, $entryType]);
        return (int)$st->fetchColumn();
    }

    /** Debited minus reversed for one (student, semester, entry_type) — what still stands. */
    /**
     * Has a sibling (another child of one of this student's parents) already
     * been charged this semester's registration fee, un-reversed? The fee is
     * one per family per semester — which is also how the registration form
     * quotes it — so the second child confirmed is not charged it again.
     */
    private static function siblingCarriesFee(int $studentUserId, int $semesterId, string $entryType): bool {
        $st = self::pdo()->prepare(
            'SELECT DISTINCT sib.child_user_id
             FROM parenthood mine
             JOIN parenthood sib ON sib.parent_user_id = mine.parent_user_id
             WHERE mine.child_user_id = ? AND sib.child_user_id <> ?'
        );
        $st->execute([$studentUserId, $studentUserId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $siblingId) {
            if (self::liveDebitCents((int)$siblingId, $semesterId, $entryType) > 0) {
                return true;
            }
        }
        return false;
    }

    /** Fees charged once per family per semester, not once per child. */
    private const ONCE_PER_FAMILY = ['registration', 'installment_plan_fee'];

    /**
     * Is this student's family paying this semester in two installments?
     * Yes when the installment plan fee is on the student's ledger or a
     * sibling's (it is one per family), or when the family chose the plan on
     * a registration that has been paid and converted for this semester —
     * which covers the time between converting and confirming a first slot.
     */
    public static function familyOnInstallmentPlan(int $studentUserId, int $semesterId): bool {
        if (self::liveDebitCents($studentUserId, $semesterId, 'installment_plan_fee') > 0
            || self::siblingCarriesFee($studentUserId, $semesterId, 'installment_plan_fee')) {
            return true;
        }
        $st = self::pdo()->prepare(
            "SELECT COUNT(*) FROM leads l
             JOIN parenthood ph ON ph.parent_user_id = l.converted_parent_user_id
             WHERE ph.child_user_id = ? AND l.semester_id = ? AND l.installment_plan = 1
               AND l.status = 'converted' AND l.amount_paid_cents > 0"
        );
        $st->execute([$studentUserId, $semesterId]);
        return (int)$st->fetchColumn() > 0;
    }

    /**
     * On the installment plan, half of a student's tuition is not due until
     * the second installment. Money already received for the family — the
     * registration payment, the parent credit — is therefore NOT used for
     * that half: it stays available for a sibling's first installment. This
     * is that half, in cents (0 off the plan). $onPlan overrides the lookup
     * (lead conversion knows the answer before the lead is marked converted).
     */
    public static function installmentHoldbackCents(int $studentUserId, ?int $semesterId, ?bool $onPlan = null): int {
        if ($semesterId === null || !($onPlan ?? self::familyOnInstallmentPlan($studentUserId, $semesterId))) {
            return 0;
        }
        return intdiv(max(0, self::liveDebitCents($studentUserId, $semesterId, 'lessons')), 2);
    }

    /**
     * Has this person's family already been charged the semester's
     * registration fee (un-reversed)? $userId is a parent — any of their
     * children counts — or an adult student paying for themself.
     */
    public static function familyRegistrationFeeCharged(int $userId, int $semesterId): bool {
        $st = self::pdo()->prepare('SELECT child_user_id FROM parenthood WHERE parent_user_id = ?');
        $st->execute([$userId]);
        foreach (array_merge([$userId], $st->fetchAll(PDO::FETCH_COLUMN)) as $id) {
            if (self::liveDebitCents((int)$id, $semesterId, 'registration') > 0) {
                return true;
            }
        }
        return false;
    }

    private static function liveDebitCents(int $studentUserId, int $semesterId, string $entryType): int {
        return self::sumCents($studentUserId, $semesterId, 'debit', $entryType)
            - self::reversedCents($studentUserId, $semesterId, $entryType);
    }

    /** Cents already reversed for a confirmation charge (matched by description). */
    private static function reversedCents(int $studentUserId, int $semesterId, string $entryType): int {
        $st = self::pdo()->prepare(
            "SELECT COALESCE(SUM(amount_cents), 0) FROM ledger_entries
             WHERE for_student_user_id=? AND semester_id=? AND accounting_type='credit'
               AND entry_type='other' AND description LIKE ?"
        );
        $st->execute([$studentUserId, $semesterId, 'Reversal: ' . str_replace('_', ' ', $entryType) . '%']);
        return (int)$st->fetchColumn();
    }

    /**
     * How many lessons the term holds for this student and how many have
     * happened: ['total' => n, 'elapsed' => k]. Cancelled lessons count as
     * neither — the family was not taught, so they cannot be late for them.
     */
    private static function lessonCountsForStudentInSemester(int $studentUserId, int $semesterId, ?string $today = null): array {
        $asOf = ($today ?? date('Y-m-d')) . ' 23:59:59';
        $st = self::pdo()->prepare(
            'SELECT COUNT(*) AS total, COALESCE(SUM(l.start_datetime <= ?), 0) AS elapsed
             FROM lessons l
             LEFT JOIN semester_lesson_reservations r ON r.id = l.semester_lesson_reservation_id
             WHERE COALESCE(r.student_user_id, l.student_user_id) = ?
               AND COALESCE(r.semester_id, l.semester_id) = ?
               AND l.cancelled_at IS NULL'
        );
        $st->execute([$asOf, $studentUserId, $semesterId]);
        $row = $st->fetch() ?: [];
        return ['total' => (int)($row['total'] ?? 0), 'elapsed' => (int)($row['elapsed'] ?? 0)];
    }

    private static function studentHasOccurredLessonInSemester(int $studentUserId, int $semesterId): bool {
        $st = self::pdo()->prepare(
            'SELECT 1 FROM lessons l
             LEFT JOIN semester_lesson_reservations r ON r.id = l.semester_lesson_reservation_id
             WHERE COALESCE(r.student_user_id, l.student_user_id) = ?
               AND COALESCE(r.semester_id, l.semester_id) = ?
               AND l.start_datetime <= NOW()
             LIMIT 1'
        );
        $st->execute([$studentUserId, $semesterId]);
        return (bool)$st->fetchColumn();
    }

    private static function studentHasConfirmedReservationInSemester(int $studentUserId, int $semesterId, ?int $excludingReservationId = null): bool {
        $sql = "SELECT 1 FROM semester_lesson_reservations
             WHERE student_user_id=? AND semester_id=? AND status='confirmed'";
        $args = [$studentUserId, $semesterId];
        if ($excludingReservationId !== null) {
            $sql .= ' AND id <> ?';
            $args[] = $excludingReservationId;
        }
        $st = self::pdo()->prepare($sql . ' LIMIT 1');
        $st->execute($args);
        return (bool)$st->fetchColumn();
    }

    private static function insertEntry(?UserContext $ctx, int $studentUserId, string $date, string $accountingType, string $entryType, int $amountCents, ?int $semesterId, string $description): int {
        $st = self::pdo()->prepare(
            'INSERT INTO ledger_entries
               (for_student_user_id, entry_date, accounting_type, entry_type, amount_cents, semester_id, description, created_by_user_id)
             VALUES (?,?,?,?,?,?,?,?)'
        );
        $st->execute([$studentUserId, $date, $accountingType, $entryType, $amountCents, $semesterId, $description, $ctx?->id]);
        return (int)self::pdo()->lastInsertId();
    }

    private static function assertPositive(int $amountCents): void {
        if ($amountCents <= 0) {
            throw new InvalidArgumentException('Amount must be positive (cents).');
        }
    }

    private static function normalizeDate(string $date, string $label = 'Date'): string {
        $ts = strtotime(trim($date));
        if (trim($date) === '' || $ts === false) {
            throw new InvalidArgumentException($label . ' is not a valid date.');
        }
        return date('Y-m-d', $ts);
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

    // ── Who may see a ledger (the API's read rule; pages may adopt it) ────

    /** Admins, the student themselves, and their parents. Not their teachers. */
    public static function canViewStudentLedger(?UserContext $ctx, int $studentUserId): bool {
        if (!$ctx) {
            return false;
        }
        if ($ctx->admin || $ctx->id === $studentUserId) {
            return true;
        }
        return in_array($ctx->id, self::parentIdsOfStudent($studentUserId), true);
    }

    public static function assertCanViewStudentLedger(?UserContext $ctx, int $studentUserId): void {
        if (!self::canViewStudentLedger($ctx, $studentUserId)) {
            throw new ForbiddenException('That account is not yours to see.');
        }
    }

    // ── Review before posting ─────────────────────────────────────────────
    //
    // The site shows the line items before any admin action posts charges.
    // A program cannot be shown a dialog, so it is asked for proof that it
    // read one: it fetches the preview, and sends the preview's total back
    // with the write. These compare the two.

    /**
     * Refuse a write whose previewed total is not what would post now.
     * $what names the action in the message ("Confirming this reservation").
     */
    public static function assertExpectedTotal(int $expectedTotalCents, int $actualTotalCents, string $what): void {
        if ($expectedTotalCents !== $actualTotalCents) {
            throw new ConflictException(
                $what . ' would now post ' . self::formatCents($actualTotalCents) . ', not the '
                . self::formatCents($expectedTotalCents) . ' that was reviewed. Preview it again and send the new total.'
            );
        }
    }

    /**
     * What confirming a slot WOULD post, as line items and one total —
     * confirmationChargesPreview() with the installment fee decided.
     * 'total_cents' is exactly what postSemesterConfirmationCharges would add
     * to the student's ledger.
     */
    public static function confirmationChargesReview(int $studentUserId, int $semesterId, int $durationMinutes, ?int $lessonCount, ?int $locationId, bool $includeInstallmentFee): array {
        $preview = self::confirmationChargesPreview($studentUserId, $semesterId, $durationMinutes, $lessonCount, $locationId);
        $lines = $preview['lines'];
        $total = (int)$preview['total_cents'];
        $feeWillPost = $includeInstallmentFee && $preview['installment_available'];
        if ($includeInstallmentFee) {
            $lines[] = [
                'entry_type' => 'installment_plan_fee',
                'description' => 'Installment plan fee',
                'amount_cents' => (int)$preview['installment_fee_cents'],
                'will_post' => $feeWillPost,
                'skip_reason' => $feeWillPost ? null
                    : ((int)$preview['installment_fee_cents'] > 0 ? 'one per family — already charged this semester' : 'this semester has no installment plan fee'),
            ];
            if ($feeWillPost) {
                $total += (int)$preview['installment_fee_cents'];
            }
        }
        $balance = self::balanceForStudentCents($studentUserId);
        return [
            'kind' => 'charges',
            'lines' => $lines,
            'total_cents' => $total,
            'installment_fee_cents' => (int)$preview['installment_fee_cents'],
            'installment_fee_available' => (bool)$preview['installment_available'],
            'family_chose_installment_plan' => (bool)$preview['installment_default'],
            'installment_note' => $preview['installment_note'],
            'student_balance_before_cents' => $balance,
            'student_balance_after_cents' => $balance + $total,
            'parent_credit_available_cents' => self::parentCreditAvailableForStudent($studentUserId),
        ];
    }

    /**
     * What un-confirming or deleting a confirmed slot WOULD credit back.
     * 'total_cents' is what reverseSemesterConfirmationCharges would post:
     * zero when the reversal is blocked (the reason says why), and the lines
     * then show what stays on the ledger for an admin to adjust by hand.
     */
    public static function reversalReview(int $studentUserId, int $semesterId, ?int $excludingReservationId = null): array {
        $preview = self::reversalPreview($studentUserId, $semesterId, $excludingReservationId);
        $lines = [];
        foreach ($preview['lines'] as $line) {
            $lines[] = [
                'entry_type' => (string)$line['entry_type'],
                'description' => 'Reversal: ' . str_replace('_', ' ', (string)$line['entry_type']),
                'amount_cents' => (int)$line['amount_cents'],
                'will_post' => (bool)$preview['will_reverse'],
                'skip_reason' => $preview['will_reverse'] ? null : $preview['blocked_reason'],
            ];
        }
        $balance = self::balanceForStudentCents($studentUserId);
        $total = $preview['will_reverse'] ? (int)$preview['total_cents'] : 0;
        return [
            'kind' => 'reversal',
            'lines' => $lines,
            'total_cents' => $total,
            'will_reverse' => (bool)$preview['will_reverse'],
            'blocked_reason' => $preview['blocked_reason'],
            'student_balance_before_cents' => $balance,
            'student_balance_after_cents' => $balance - $total,
        ];
    }

    /** Line items for a slot nobody holds yet, at a named rate — an estimate for a lead not converted yet. */
    public static function confirmationChargesEstimate(array $semester, int $durationMinutes, string $rate = 'resident', ?int $lessonCount = null): array {
        $lines = [];
        foreach (self::confirmationChargeAmounts($semester, $durationMinutes, $lessonCount, isset(self::RATE_LABELS[$rate]) ? $rate : 'resident') as $entryType => [$amountCents, $description]) {
            if ($amountCents > 0) {
                $lines[] = ['entry_type' => $entryType, 'description' => $description, 'amount_cents' => $amountCents];
            }
        }
        return $lines;
    }

    /**
     * Run the installment-fee sweep now, having reviewed what it would do:
     * $expectedTotalCents is the sum of the fees the dry run listed.
     */
    public static function applyInstallmentFeesReviewed(UserContext $ctx, int $expectedTotalCents, ?string $today = null): array {
        self::assertAdmin($ctx);
        $preview = self::applyAutomaticInstallmentFees($ctx, $today, true);
        self::assertExpectedTotal($expectedTotalCents, array_sum(array_column($preview['applied'], 'amount_cents')), 'Running the installment fee sweep');
        return self::applyAutomaticInstallmentFees($ctx, $today, false);
    }

    /**
     * Where every student of a semester stands for that term: one row per
     * student who has a live reservation in it or a ledger line tagged with
     * it, by name. Each row is that term's line from
     * semesterBalancesForStudent (charged, paid, balance, behind, next_due)
     * plus the student's all-time balance.
     */
    public static function balancesForSemester(int $semesterId, ?string $today = null): array {
        $st = self::pdo()->prepare(
            "SELECT u.id, u.first_name, u.last_name, u.preferred_name
             FROM users u
             WHERE u.is_deleted = 0 AND (
                 EXISTS (SELECT 1 FROM semester_lesson_reservations r
                         WHERE r.student_user_id = u.id AND r.semester_id = ? AND r.status <> 'deleted')
              OR EXISTS (SELECT 1 FROM ledger_entries le WHERE le.for_student_user_id = u.id AND le.semester_id = ?))
             ORDER BY u.last_name, u.first_name, u.id"
        );
        $st->execute([$semesterId, $semesterId]);
        $rows = [];
        foreach ($st->fetchAll() as $student) {
            $term = ['charged_cents' => 0, 'paid_cents' => 0, 'balance_cents' => 0, 'behind' => false,
                     'behind_reason' => null, 'next_due' => null, 'on_installment_plan' => false];
            foreach (self::semesterBalancesForStudent((int)$student['id'], $today) as $row) {
                if ($row['semester_id'] === $semesterId) {
                    $term = array_intersect_key($row, $term);
                }
            }
            $rows[] = ['student_user_id' => (int)$student['id'], 'first_name' => (string)$student['first_name'],
                       'last_name' => (string)$student['last_name'], 'preferred_name' => $student['preferred_name'],
                       'total_balance_cents' => self::balanceForStudentCents((int)$student['id'])] + $term;
        }
        return $rows;
    }
}
