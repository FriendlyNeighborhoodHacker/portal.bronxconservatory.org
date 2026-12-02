<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../www/api/_lib/api.php';

/**
 * What the management classes gained so the API and the pages share one set
 * of rules (docs/api-spec.md §2.5, §3, §6 phase 0): who may read what, the
 * reviews of charges before they post, safe retries, and the page logic that
 * moved out of the pages.
 */
final class ApiSupportTest extends TestCase
{
    private UserContext $admin;

    protected function setUp(): void
    {
        test_reset_all();
        $this->admin = fx_admin_ctx();
    }

    protected function tearDown(): void
    {
        pdo()->exec("DELETE FROM locations WHERE name = 'Annex'");
    }

    /** A semester with four class dates starting in ten days, one teacher, and a pending reservation for one student. */
    private function booked(string $startTime = '10:00', int $duration = 30): array
    {
        $teacher = fx_teacher();
        $student = fx_student();
        [$semesterId, $locationId, , $day, $dates] = fx_semester_with_dates($this->admin, $teacher, date('Y-m-d', strtotime('+10 days')), 4);
        $reservationId = ReservationManagement::createReservation($this->admin, [
            'semester_id' => $semesterId, 'teacher_user_id' => $teacher, 'location_id' => $locationId, 'student_user_id' => $student,
            'day_of_week' => $day, 'start_time' => $startTime, 'duration_minutes' => $duration,
        ]);
        return compact('teacher', 'student', 'semesterId', 'locationId', 'day', 'dates', 'reservationId');
    }

    // ── Who may read what ──────────────────────────────────────────────────

    public function testWhoMaySeeAStudentAndTheirLedger(): void
    {
        $b = $this->booked();
        $parent = fx_parent_of($b['student']);
        $otherTeacher = fx_teacher('Otto', 'Other');
        $otherParent = fx_parent_of(fx_student('Sib', 'Ling'), 'Olga', 'Other');
        $ctx = fn(int $id) => new UserContext($id, false);

        foreach ([[$this->admin, true, true], [$ctx($b['student']), true, true], [$ctx($parent), true, true],
                  [$ctx($b['teacher']), true, false],        // their teacher sees the student, not the family's money
                  [$ctx($otherTeacher), false, false], [$ctx($otherParent), false, false], [null, false, false]] as $i => [$who, $student, $ledger]) {
            $this->assertSame($student, StudentTeacherManagement::canViewStudent($who, $b['student']), "student, case {$i}");
            $this->assertSame($ledger, Billing::canViewStudentLedger($who, $b['student']), "ledger, case {$i}");
        }
        $this->assertTrue(UserManagement::canView($ctx($parent), $b['student']));
        $this->assertFalse(UserManagement::canView($ctx($b['teacher']), $b['student']), 'the full record is for the office and the family');

        // A substitute for one lesson teaches the student too.
        ReservationManagement::setStatus($this->admin, $b['reservationId'], 'confirmed');
        $lessonId = ReservationManagement::lessonIdsForReservation($b['reservationId'])[0];
        LessonManagement::setSubstituteTeacher($this->admin, $lessonId, $otherTeacher);
        $this->assertTrue(StudentTeacherManagement::canViewStudent($ctx($otherTeacher), $b['student']));

        foreach ([fn() => StudentTeacherManagement::assertCanViewStudent($ctx($otherParent), $b['student']),
                  fn() => Billing::assertCanViewStudentLedger($ctx($b['teacher']), $b['student']),
                  fn() => UserManagement::assertCanView($ctx($otherTeacher), $b['student']),
                  fn() => LessonManagement::assertCanViewLesson($ctx($otherParent), $lessonId)] as $refused) {
            try {
                $refused();
                $this->fail('allowed');
            } catch (ForbiddenException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        LessonManagement::assertCanViewLesson($ctx($parent), $lessonId);
        $this->expectException(NotFoundException::class);
        LessonManagement::assertCanViewLesson($this->admin, 424242);
    }

    public function testATeacherIsShownAStudentsNameAndSharedLessonsNotTheirDetailsOrMoney(): void
    {
        $b = $this->booked();
        pdo()->exec("UPDATE users SET medical_notes = 'Asthma', cell_phone = '718-555-0101' WHERE id = " . $b['student']);
        $forTeacher = ApiViews::studentDetail(new UserContext($b['teacher'], false), $b['student'], $b['semesterId']);
        $this->assertSame(['id', 'first_name', 'last_name', 'preferred_name', 'name', 'photo_url', 'instruments'], array_keys($forTeacher['student']));
        $this->assertArrayNotHasKey('balance', $forTeacher);
        $this->assertArrayNotHasKey('parents', $forTeacher);
        $this->assertCount(1, $forTeacher['reservations']);
        $this->assertStringNotContainsString('Asthma', json_encode($forTeacher));

        $forAdmin = ApiViews::studentDetail($this->admin, $b['student'], $b['semesterId']);
        $this->assertSame('Asthma', $forAdmin['student']['medical_notes']);
        $this->assertArrayHasKey('demographic', $forAdmin['student']['profile']);
        $forFamily = ApiViews::studentDetail(new UserContext(fx_parent_of($b['student']), false), $b['student'], $b['semesterId']);
        $this->assertArrayHasKey('balance', $forFamily);
        $this->assertArrayNotHasKey('demographic', $forFamily['student']['profile'], 'the demographic is never shown to families');
    }

    // ── Reviews before posting ─────────────────────────────────────────────

    public function testAStatusChangeReviewIsExactlyWhatWouldPost(): void
    {
        $b = $this->booked();
        $review = ReservationManagement::statusChangeReview($b['reservationId'], 'confirmed');
        $this->assertSame('charges', $review['kind']);
        $this->assertSame(['registration' => 5000, 'lessons' => 30000, 'recital_fee' => 2500], array_column($review['lines'], 'amount_cents', 'entry_type'));
        $this->assertSame(37500, $review['total_cents']);
        $this->assertSame(37500 + 2500, ReservationManagement::statusChangeReview($b['reservationId'], 'confirmed', true)['total_cents']);
        $this->assertSame('none', ReservationManagement::statusChangeReview($b['reservationId'], 'pending_confirmation')['kind']);
        $this->assertSame(0, Billing::balanceForStudentCents($b['student']), 'a review posts nothing');

        try {
            ReservationManagement::setStatusReviewed($this->admin, $b['reservationId'], 'confirmed', 30000);
            $this->fail('confirmed against the wrong total');
        } catch (ConflictException $e) {
            $this->assertStringContainsString('$375.00', $e->getMessage());
        }
        $this->assertSame('pending_reach_out', ReservationManagement::findReservation($b['reservationId'])['status']);

        ReservationManagement::setStatusReviewed($this->admin, $b['reservationId'], 'confirmed', 37500);
        $this->assertSame(37500, Billing::balanceForStudentCents($b['student']), 'the review was the truth');

        // A sibling confirmed next is not charged the family's registration fee again, and the review says so.
        $parent = fx_parent_of($b['student']);
        $sibling = fx_student('Sib', 'Ling');
        StudentTeacherManagement::linkParentChild($this->admin, $parent, $sibling);
        $second = ReservationManagement::createReservation($this->admin, ['semester_id' => $b['semesterId'], 'teacher_user_id' => $b['teacher'],
            'location_id' => $b['locationId'], 'student_user_id' => $sibling, 'day_of_week' => $b['day'], 'start_time' => '11:00']);
        $siblingReview = ReservationManagement::statusChangeReview($second, 'confirmed');
        $this->assertSame(32500, $siblingReview['total_cents']);
        $this->assertFalse($siblingReview['lines'][0]['will_post']);
        ReservationManagement::setStatusReviewed($this->admin, $second, 'confirmed', 32500);
        $this->assertSame(32500, Billing::balanceForStudentCents($sibling));

        // Leaving confirmed reverses what stands, and deleting does the same.
        $back = ReservationManagement::statusChangeReview($b['reservationId'], 'pending_confirmation');
        $this->assertSame(['reversal', true, 37500], [$back['kind'], $back['will_reverse'], $back['total_cents']]);
        $this->assertSame(37500, ReservationManagement::deleteReview($b['reservationId'])['total_cents']);
        $this->assertSame('none', ReservationManagement::deleteReview(ReservationManagement::createReservation($this->admin, ['semester_id' => $b['semesterId'],
            'teacher_user_id' => $b['teacher'], 'location_id' => $b['locationId'], 'student_user_id' => fx_student('Pen', 'Ding'), 'day_of_week' => $b['day'], 'start_time' => '12:00']))['kind']);
        ReservationManagement::deleteReservationReviewed($this->admin, $b['reservationId'], 37500);
        $this->assertSame(0, Billing::balanceForStudentCents($b['student']));
    }

    public function testAReversalThatIsBlockedReviewsAsNothingToPost(): void
    {
        $b = $this->booked();
        ReservationManagement::setStatus($this->admin, $b['reservationId'], 'confirmed');
        // The student has now had a lesson: the site leaves the charges for an admin to adjust by hand.
        pdo()->exec('UPDATE lessons SET start_datetime = NOW() - INTERVAL 1 DAY WHERE id = ' . ReservationManagement::lessonIdsForReservation($b['reservationId'])[0]);
        $review = ReservationManagement::statusChangeReview($b['reservationId'], 'pending_confirmation');
        $this->assertFalse($review['will_reverse']);
        $this->assertSame(0, $review['total_cents']);
        $this->assertStringContainsString('already had a lesson', (string)$review['blocked_reason']);
        $this->assertSame(37500, array_sum(array_column($review['lines'], 'amount_cents')), 'what stays on the ledger is still listed');

        ReservationManagement::setStatusReviewed($this->admin, $b['reservationId'], 'pending_confirmation', 0);
        $this->assertSame(37500, Billing::balanceForStudentCents($b['student']), 'nothing was reversed, as reviewed');
    }

    public function testChangingAConfirmedReservationsLengthPostsTheReviewedRefundAndCharge(): void
    {
        $b = $this->booked();
        try {
            ReservationManagement::durationChangeReview($b['reservationId'], 60);
            $this->fail('reviewed a pending reservation');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('confirmed', $e->getMessage());
        }
        ReservationManagement::setStatus($this->admin, $b['reservationId'], 'confirmed');
        $review = ReservationManagement::durationChangeReview($b['reservationId'], 60);
        $this->assertSame([30, 60, 30000, 60000], [$review['original_duration_minutes'], $review['new_duration_minutes'], $review['original_fee_cents'], $review['new_fee_cents']]);
        $this->assertSame(4, $review['lessons_remaining']);

        foreach ([[60, -1, 0, 'non-negative'], [30, 0, 0, 'not changed']] as [$minutes, $refund, $charge, $why]) {
            try {
                ReservationManagement::changeConfirmedDuration($this->admin, $b['reservationId'], $minutes, $refund, $charge);
                $this->fail($why);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }
        $before = Billing::balanceForStudentCents($b['student']);
        ReservationManagement::changeConfirmedDuration($this->admin, $b['reservationId'], 60, $review['refund_cents'], $review['new_charge_cents']);
        $this->assertSame(60, (int)ReservationManagement::findReservation($b['reservationId'])['duration_minutes']);
        $this->assertSame($before - $review['refund_cents'] + $review['new_charge_cents'], Billing::balanceForStudentCents($b['student']));
        $this->assertSame([60], array_values(array_unique(array_map('intval', array_column(
            LessonManagement::lessonsForStudentsInSemesters([$b['student']], [$b['semesterId']]), 'duration_minutes')))));

        // A length that will not fit moves no money.
        ReservationManagement::createReservation($this->admin, ['semester_id' => $b['semesterId'], 'teacher_user_id' => $b['teacher'], 'location_id' => $b['locationId'],
            'student_user_id' => fx_student('Next', 'Slot'), 'day_of_week' => $b['day'], 'start_time' => '11:00']);
        $balance = Billing::balanceForStudentCents($b['student']);
        try {
            ReservationManagement::changeConfirmedDuration($this->admin, $b['reservationId'], 90, 0, 99900);
            $this->fail('ran into the next lesson');
        } catch (ConflictException $e) {
            $this->assertSame($balance, Billing::balanceForStudentCents($b['student']));
        }
    }

    public function testTheInstallmentSweepRunsOnlyAgainstItsReviewedTotalAndSemesterBalancesListEveryone(): void
    {
        $teacher = fx_teacher();
        $student = fx_student();
        // A semester already in progress, so the sweep applies.
        [$semesterId, $locationId, , $day] = fx_semester_with_dates($this->admin, $teacher, date('Y-m-d', strtotime('-20 days')), 8);
        $reservationId = ReservationManagement::createReservation($this->admin, ['semester_id' => $semesterId, 'teacher_user_id' => $teacher, 'location_id' => $locationId,
            'student_user_id' => $student, 'day_of_week' => $day, 'start_time' => '10:00', 'status' => 'confirmed']);
        $this->assertGreaterThan(0, $reservationId);

        $rows = Billing::balancesForSemester($semesterId);
        $this->assertCount(1, $rows);
        $this->assertSame([$student, 37500, 0, 37500, true], [$rows[0]['student_user_id'], $rows[0]['charged_cents'], $rows[0]['paid_cents'], $rows[0]['balance_cents'], $rows[0]['behind']]);

        $preview = Billing::applyAutomaticInstallmentFees($this->admin, null, true);
        $this->assertSame([2500], array_column($preview['applied'], 'amount_cents'));
        try {
            Billing::applyInstallmentFeesReviewed($this->admin, 0);
            $this->fail('ran against a stale total');
        } catch (ConflictException $e) {
            $this->assertSame(37500, Billing::balanceForStudentCents($student));
        }
        Billing::applyInstallmentFeesReviewed($this->admin, 2500);
        $this->assertSame(40000, Billing::balanceForStudentCents($student));
        $this->assertSame([], Billing::applyAutomaticInstallmentFees($this->admin, null, true)['applied'], 'and not twice');
    }

    // ── Safe to retry ──────────────────────────────────────────────────────

    public function testARequestIdIsClaimedOnceAndReplaysItsAnswer(): void
    {
        $user = $this->admin->id;
        $params = ['student_user_id' => 5, 'amount_cents' => 100, 'request_id' => 'r1'];
        $this->assertNull(ApiRequests::claim($user, 'r1', 'billing/record_payment', $params), 'first time: go ahead');
        try {
            ApiRequests::claim($user, 'r1', 'billing/record_payment', $params);
            $this->fail('claimed twice while the first was still running');
        } catch (ConflictException $e) {
            $this->assertStringContainsString('not finished', $e->getMessage());
        }
        ApiRequests::complete($user, 'r1', ['entry' => ['id' => 9]]);
        $this->assertSame(['entry' => ['id' => 9]], ApiRequests::claim($user, 'r1', 'billing/record_payment', $params));
        // The order of the parameters does not matter; their contents and the endpoint do.
        $this->assertNotNull(ApiRequests::claim($user, 'r1', 'billing/record_payment', array_reverse($params, true)));
        foreach ([['billing/apply_scholarship', $params], ['billing/record_payment', ['amount_cents' => 200] + $params]] as [$endpoint, $other]) {
            try {
                ApiRequests::claim($user, 'r1', $endpoint, $other);
                $this->fail('the id was reused for something else');
            } catch (ConflictException $e) {
                $this->assertStringContainsString('different request', $e->getMessage());
            }
        }
        // A failed attempt lets go of its id; a different person's ids are their own.
        $this->assertNull(ApiRequests::claim($user, 'r2', 'billing/record_payment', $params));
        ApiRequests::release($user, 'r2');
        $this->assertNull(ApiRequests::claim($user, 'r2', 'billing/record_payment', $params));
        $this->assertNull(ApiRequests::claim(fx_user('Other', 'Person'), 'r1', 'billing/record_payment', $params));
        $this->expectException(InvalidArgumentException::class);
        ApiRequests::claim($user, '  ', 'billing/record_payment', $params);
    }

    // ── People ─────────────────────────────────────────────────────────────

    public function testAddingAStudentOrTeacherAdoptsTheAccountAnEmailAlreadyHas(): void
    {
        $piano = (int)InstrumentCatalog::findByName('Piano')['id'];
        $violin = (int)InstrumentCatalog::findByName('Violin')['id'];
        $made = StudentTeacherManagement::createStudent($this->admin, ['first_name' => 'Nia', 'last_name' => 'New', 'email' => 'nia@example.org', 'class_of' => '2034', 'instrument_ids' => [$piano]]);
        $this->assertFalse($made['existed']);
        $this->assertSame('2034', (string)StudentTeacherManagement::findStudentProfile($made['id'])['class_of']);

        // The same email again: the same person, now also a teacher, instruments merged.
        $again = StudentTeacherManagement::createStudent($this->admin, ['first_name' => 'Nia', 'last_name' => 'New', 'email' => 'NIA@example.org', 'instrument_ids' => [$violin]]);
        $this->assertSame([$made['id'], true], [$again['id'], $again['existed']]);
        $this->assertSame(['Piano', 'Violin'], InstrumentCatalog::namesForStudent($made['id']));
        $teacher = StudentTeacherManagement::createTeacher($this->admin, ['first_name' => 'Nia', 'last_name' => 'New', 'email' => 'nia@example.org', 'gender' => 'female', 'instrument_ids' => [$piano]]);
        $this->assertSame($made['id'], $teacher['id']);
        $this->assertSame('female', StudentTeacherManagement::findTeacherProfile($made['id'])['gender']);
        $this->assertNull(StudentTeacherManagement::findTeacherProfile(fx_student()));

        $this->assertSame([$made['id']], array_map('intval', array_column(UserManagement::findActiveByName(' nia ', 'NEW'), 'id')));
        $this->assertSame([], UserManagement::findActiveByName('Nobody', 'Here'));
        $this->expectException(ForbiddenException::class);
        StudentTeacherManagement::createStudent(new UserContext($made['id'], false), ['first_name' => 'A', 'last_name' => 'B']);
    }

    public function testAdminAndDeveloperFlagsFollowTheRulesOfTheUsersPage(): void
    {
        $noLogin = fx_user('No', 'Login');
        $staff = fx_user('Stella', 'Staff', ['email' => 'stella@example.org']);
        $refused = function (callable $try, string $class): void {
            try {
                $try();
                $this->fail('allowed');
            } catch (\Throwable $e) {
                $this->assertInstanceOf($class, $e, $e->getMessage());
            }
        };
        $refused(fn() => UserManagement::setRoleFlag($this->admin, $this->admin->id, 'admin', false), ForbiddenException::class);
        $refused(fn() => UserManagement::setRoleFlag($this->admin, $noLogin, 'admin', true), InvalidArgumentException::class);
        $refused(fn() => UserManagement::setRoleFlag($this->admin, $staff, 'developer', true), ForbiddenException::class);   // I am not a developer
        $refused(fn() => UserManagement::setRoleFlag($this->admin, $staff, 'owner', true), InvalidArgumentException::class);
        $refused(fn() => UserManagement::setRoleFlag(new UserContext($staff, false), $noLogin, 'admin', true), ForbiddenException::class);

        UserManagement::setRoleFlag($this->admin, $staff, 'admin', true);
        $this->assertSame(1, (int)UserManagement::findById($staff)['is_admin']);
        pdo()->exec('UPDATE users SET is_developer = 1 WHERE id = ' . $this->admin->id);
        UserManagement::setRoleFlag($this->admin, $staff, 'developer', true);
        $this->assertSame(1, (int)UserManagement::findById($staff)['is_developer']);

        // An email address belongs to one account.
        $refused(fn() => UserManagement::updateProfile($this->admin, $noLogin, ['email' => 'Stella@example.org']), InvalidArgumentException::class);
        UserManagement::updateProfile($this->admin, $staff, ['email' => 'stella@example.org', 'cell_phone' => '718-555-0100']);
        // A password reset is for someone who can already sign in.
        $refused(fn() => UserManagement::sendPasswordResetByAdmin($this->admin, $staff), InvalidArgumentException::class);
        $refused(fn() => UserManagement::sendPasswordResetByAdmin($this->admin, 424242), NotFoundException::class);
    }

    // ── The schedule ───────────────────────────────────────────────────────

    public function testOpenSlotsAreTheGapsInATeachersWholeDay(): void
    {
        $b = $this->booked('10:00', 60);
        HoldBlockManagement::createHoldBlockReservation($this->admin, ['semester_id' => $b['semesterId'], 'teacher_user_id' => $b['teacher'], 'location_id' => $b['locationId'],
            'day_of_week' => $b['day'], 'start_time' => '12:00', 'duration_minutes' => 60, 'title' => 'Lunch']);

        $open = ScheduleGridData::openSlots($b['semesterId'], 30);
        $this->assertCount(1, $open);
        $this->assertSame([$b['teacher'], $b['locationId'], $b['day']], [$open[0]['teacher_user_id'], $open[0]['location_id'], $open[0]['day_of_week']]);
        $this->assertSame([['from' => '09:00', 'to' => '10:00'], ['from' => '11:00', 'to' => '12:00'], ['from' => '13:00', 'to' => '17:00']], $open[0]['windows']);
        // A two-hour lesson fits only in the afternoon; a five-hour one nowhere.
        $this->assertSame([['from' => '13:00', 'to' => '17:00']], ScheduleGridData::openSlots($b['semesterId'], 120)[0]['windows']);
        $this->assertSame([], ScheduleGridData::openSlots($b['semesterId'], 300));

        $piano = (int)InstrumentCatalog::findByName('Piano')['id'];
        $this->assertSame([], ScheduleGridData::openSlots($b['semesterId'], 30, ['instrument_id' => $piano]), 'this teacher does not teach piano');
        InstrumentCatalog::setTeacherInstruments($this->admin, $b['teacher'], [$piano]);
        $this->assertCount(1, ScheduleGridData::openSlots($b['semesterId'], 30, ['instrument_id' => $piano]));
        $this->assertSame([], ScheduleGridData::openSlots($b['semesterId'], 30, ['teacher_user_id' => fx_teacher('Otto', 'Other')]));
        $this->assertSame([], ScheduleGridData::openSlots($b['semesterId'], 30, ['day_of_week' => ($b['day'] + 1) % 7]));
    }

    public function testAClassDateSavedByHandBringsTheLessonsAlong(): void
    {
        $b = $this->booked();
        ReservationManagement::setStatus($this->admin, $b['reservationId'], 'confirmed');
        $this->assertCount(4, ReservationManagement::lessonIdsForReservation($b['reservationId']));

        // A fifth Saturday: hours default to the location's declared ones, and the reservation gains a lesson.
        $fifth = date('Y-m-d', strtotime('+4 weeks', strtotime($b['dates'][0])));
        $id = SemesterManagement::saveClassDate($this->admin, $b['semesterId'], $b['locationId'], $fifth, 'active', 'Day 5');
        $row = SemesterManagement::findLocationDate($id);
        $this->assertSame(['09:00:00', '17:00:00', 'Day 5'], [$row['start_time'], $row['end_time'], $row['title']]);
        $this->assertCount(5, ReservationManagement::lessonIdsForReservation($b['reservationId']));

        // Made a break: that day's future lesson goes, and the title given is kept on the calendar.
        SemesterManagement::saveClassDate($this->admin, $b['semesterId'], $b['locationId'], $fifth, 'inactive', 'Holiday Week');
        $this->assertCount(4, ReservationManagement::lessonIdsForReservation($b['reservationId']));
        $this->assertSame('inactive', SemesterManagement::findLocationDate($id)['status']);
        SemesterManagement::deleteClassDate($this->admin, $id);
        $this->assertNull(SemesterManagement::findLocationDate($id));

        foreach ([['2019-01-05', 'outside'], [date('Y-m-d', strtotime('+1 day', strtotime($b['dates'][0]))), 'no declared hours']] as [$date, $why]) {
            try {
                SemesterManagement::saveClassDate($this->admin, $b['semesterId'], $b['locationId'], $date);
                $this->fail($why);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }
        $this->expectException(NotFoundException::class);
        SemesterManagement::deleteClassDate($this->admin, 424242);
    }

    // ── Leads ──────────────────────────────────────────────────────────────

    public function testALeadsSlotsAreCheckedBeforeAnyoneIsCreated(): void
    {
        $b = $this->booked();
        $free = ['semester_id' => $b['semesterId'], 'teacher_user_id' => $b['teacher'], 'location_id' => $b['locationId'], 'day_of_week' => $b['day'], 'start_time' => '11:00', 'duration_minutes' => 30];
        LeadManagement::assertPlacementsFree([$free, ['start_time' => '11:30'] + $free]);
        foreach ([[[$free, $free], 'same teacher at the same time'], [[['start_time' => '10:00'] + $free], '']] as [$picks, $why]) {
            try {
                LeadManagement::assertPlacementsFree($picks);
                $this->fail('a clash was let through');
            } catch (ConflictException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }

        $leadId = LeadManagement::createInquiryLead(null, ['first_name' => 'Lena', 'last_name' => 'Lead', 'email' => 'lena@example.org', 'phone' => '7185550100'],
            ['first_name' => 'Leo', 'last_name' => 'Lead', 'age' => 9, 'enrollment_status' => 'new', 'instruments_of_interest' => ['Piano'], 'instruments_other' => '']);
        $leadStudentId = (int)LeadManagement::studentsForLead($leadId)[0]['id'];
        $options = ['students' => [$leadStudentId => ['reservation' => ['start_time' => '10:00'] + $free]]];

        $review = LeadManagement::conversionReview($leadId, $options);
        $this->assertNotNull($review['slot_conflict'], 'the taken slot shows in the review');
        $this->assertSame(0, $review['payment_cents']);
        $this->assertNull($review['parent']['adopts_existing_user_id']);
        $this->assertSame('pending_confirmation', $review['students'][0]['reservation']['status']);
        try {
            LeadManagement::convertLeadReviewed($this->admin, $leadId, $options, 0);
            $this->fail('converted into a taken slot');
        } catch (ConflictException $e) {
            $this->assertNull(UserManagement::findByEmailAnyState('lena@example.org'), 'nobody was created for a conversion that could not finish');
        }
        // The payment reviewed must be the payment on the lead.
        try {
            LeadManagement::convertLeadReviewed($this->admin, $leadId, [], 5000);
            $this->fail('converted against the wrong payment');
        } catch (ConflictException $e) {
            $this->assertStringContainsString('$0.00', $e->getMessage());
        }
        $options['students'][$leadStudentId]['reservation']['start_time'] = '11:00';
        $this->assertNull(LeadManagement::conversionReview($leadId, $options)['slot_conflict']);
        $result = LeadManagement::convertLeadReviewed($this->admin, $leadId, $options, 0);
        $this->assertCount(1, $result['reservation_ids']);
        $this->assertFalse($result['reservations_confirmed']);
        $this->assertSame((int)$result['parent_user_id'], LeadManagement::conversionReview($leadId, [])['parent']['adopts_existing_user_id']);
    }

    // ── Settings and imports ───────────────────────────────────────────────

    public function testSettingsAreCheckedBeforeAnyIsSavedAndTheChangeIsLogged(): void
    {
        $semesterId = fx_semester($this->admin);
        $before = Settings::get('contact_phone');
        foreach ([[['timezone' => 'Mars/Olympus'], 'time zone'], [['registration_semester_id' => '99999'], 'does not exist'],
                  [['inquiry_notification_email' => 'not-an-email'], 'email'], [['site_base_url' => 'portal.example.org'], 'http'],
                  [['login_image_file_id' => '5'], 'not a setting'], [['made_up_key' => 'x'], 'not a setting']] as [$values, $why]) {
            try {
                Settings::updateFromAdmin($this->admin, ['contact_phone' => '(000) 000-0000'] + $values);
                $this->fail(json_encode($values));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }
        $this->assertSame($before, Settings::get('contact_phone'), 'a refused save changes nothing, not even the valid part');

        $saved = Settings::updateFromAdmin($this->admin, ['registration_semester_id' => (string)$semesterId, 'timezone' => 'America/Chicago',
            'inquiry_semester_options' => "Fall 2031\n\n Spring 2032 ", 'announcement' => "  Two lines\nkept  "]);
        $this->assertSame(['registration_semester_id', 'timezone', 'inquiry_semester_options', 'announcement'], $saved);
        $this->assertSame($semesterId, Settings::registrationSemesterId());
        $this->assertSame(['Fall 2031', 'Spring 2032'], Settings::inquirySemesterOptions());
        $this->assertSame("  Two lines\nkept  ", Settings::get('announcement'), 'free text is kept as typed');
        Settings::updateFromAdmin($this->admin, ['registration_semester_id' => '', 'timezone' => 'America/New_York', 'inquiry_semester_options' => ['Fall 2026'], 'announcement' => '']);
        $this->assertNull(Settings::registrationSemesterId());
        $this->assertSame(2, (int)pdo()->query("SELECT COUNT(*) FROM activity_log WHERE action_type = 'settings.updated'")->fetchColumn());

        $this->expectException(ForbiddenException::class);
        Settings::updateFromAdmin(new UserContext(fx_user('Pat', 'Parent'), false), ['contact_phone' => 'x']);
    }

    public function testAnImportIsValidatedFromCsvTextTheWayThePagesDoIt(): void
    {
        $this->assertSame(array_keys(ImportFlows::all()), array_keys(import_flows_for_test()));
        $result = ImportFlows::validate('locations', "Location Name,Where\nAnnex,5 Elm St\n,nowhere\n", null, ['Where' => 'address']);
        $this->assertSame(['name', 'address'], $result['mapping']);
        $this->assertSame(['valid', 'error'], array_column($result['rows'], 'status'));
        $this->assertSame('5 Elm St', $result['rows'][0]['data']['address']);
        $class = $result['class'];
        $this->assertSame(['created' => 1, 'updated' => 0, 'skipped' => 1], $class::commit($this->admin, $result['rows'], $result['context']));

        foreach ([['nope', 'x', null, [], 'Unknown import type'], ['location_dates', "Date\n2030-01-01\n", null, [], 'needs a semester'],
                  ['locations', "Location Name\nAnnex\n", null, ['Missing' => 'name'], 'does not have'],
                  ['locations', "Location Name\nAnnex\n", null, ['Location Name' => 'colour'], 'unknown field'],
                  ['locations', "Location Name\n", null, [], 'at least one data row']] as [$type, $csv, $semester, $mapping, $why]) {
            try {
                ImportFlows::validate($type, $csv, $semester, $mapping);
                $this->fail($why);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }
    }
}

/** The import pages' own list, read the way admin/import/import_ui.php builds it. */
function import_flows_for_test(): array
{
    $source = (string)file_get_contents(__DIR__ . '/../../../www/admin/import/import_ui.php');
    PHPUnit\Framework\Assert::assertStringContainsString('return ImportFlows::all();', $source, 'the import pages read the shared list');
    return ImportFlows::all();
}
