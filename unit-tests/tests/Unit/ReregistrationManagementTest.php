<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ReregistrationManagementTest extends TestCase
{
    private UserContext $ctx;
    private int $teacher;
    private int $student;
    private int $parent;
    private int $fall;
    private int $spring;
    private int $locationId;
    private int $day;

    protected function setUp(): void
    {
        test_reset_all();
        $this->ctx = fx_admin_ctx();
        $this->teacher = fx_teacher('Marisol', 'Vega');
        [$this->fall, $this->locationId, , $this->day] =
            fx_semester_with_dates($this->ctx, $this->teacher, '2030-09-07', 4);
        [$this->spring] =
            fx_semester_with_dates($this->ctx, $this->teacher, '2031-02-01', 4, 'spring', 2031);
        Settings::set('registration_semester_id', (string)$this->spring);

        $this->student = fx_student('Lucia', 'Ramos');
        $this->parent = fx_parent_of($this->student, 'Rosa', 'Ramos');
        UserManagement::updateProfile($this->ctx, $this->parent, [
            'email' => 'rosa@example.org', 'cell_phone' => '718-555-0110',
            'address_street_1' => '100 Willis Ave', 'address_city' => 'Bronx',
            'address_state' => 'NY', 'address_zip' => '10454',
        ]);
        InstrumentCatalog::addStudentInstruments($this->ctx, $this->student, [LeadManagement::instrumentIdForChoice('Piano')]);
        $this->reserve($this->fall, $this->student, '10:00', 'confirmed');
    }

    private function reserve(int $semesterId, int $studentId, string $time, string $status, int $minutes = 30): int
    {
        return ReservationManagement::createReservation($this->ctx, [
            'semester_id' => $semesterId, 'teacher_user_id' => $this->teacher, 'location_id' => $this->locationId,
            'student_user_id' => $studentId, 'day_of_week' => $this->day, 'start_time' => $time,
            'duration_minutes' => $minutes, 'status' => $status,
        ], ['post_charges' => false]);
    }

    private function sibling(string $first, string $time): int
    {
        $id = fx_student($first, 'Ramos');
        StudentTeacherManagement::linkParentChild($this->ctx, $this->parent, $id, 'mother');
        InstrumentCatalog::addStudentInstruments($this->ctx, $id, [LeadManagement::instrumentIdForChoice('Violin')]);
        $this->reserve($this->fall, $id, $time, 'confirmed');
        return $id;
    }

    private function changes(array $state): array
    {
        return ReregistrationManagement::lessonChanges($state['reregister'], $state['students'], $state['scheduling']);
    }

    /** Submit the wizard state as submit_eval.php does. */
    private function submit(array $state, bool $installment = false): int
    {
        return LeadManagement::createLead(
            new UserContext($this->parent, false), $this->spring, $state['family'],
            ReregistrationManagement::leadStudents($state['reregister'], $state['students']),
            $state['scheduling'], $installment, $state['lead_id'] ?? null,
            ['family_user_id' => $state['reregister']['family_user_id'],
             'keeps_current_lessons' => !$this->changes($state)]
        );
    }

    private function pay(int $leadId): void
    {
        LeadManagement::attachPaymentIntent(null, $leadId, 'pi_' . $leadId);
        LeadManagement::recordLeadPayment(
            $leadId, (int)LeadManagement::findLead($leadId)['amount_due_now_cents'], 'pi_' . $leadId);
    }

    private function rowCount(string $table): int
    {
        return (int)pdo()->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    }

    // ===== Filling in the form =====

    public function testFormIsFilledInFromTheFamilysRecords(): void
    {
        $state = ReregistrationManagement::wizardState($this->parent, $this->spring);

        $this->assertSame('Rosa', $state['family']['first_name']);
        $this->assertSame('10454', $state['family']['address_zip']);
        $this->assertCount(1, $state['students']);
        $this->assertSame('Lucia', $state['students'][0]['first_name']);
        $this->assertSame('Piano', $state['students'][0]['instrument']);
        $this->assertSame(30, $state['students'][0]['lesson_length_minutes']);
        $this->assertSame('Access Bronx Charter School', $state['scheduling']['location_preference']);
        $this->assertSame(['Saturday'], $state['scheduling']['preferred_days']);
        $this->assertSame(['9-11'], $state['scheduling']['availability_blocks']);
        $this->assertSame([], $this->changes($state));
    }

    public function testPrepopulatedReservationIsTheOneRenewed(): void
    {
        ReservationManagement::carryForwardFromSemester($this->ctx, $this->spring, $this->fall);
        $lessons = ReregistrationManagement::lessonsForUser($this->parent, $this->spring)['lessons'];
        $this->assertCount(1, $lessons, 'one lesson, not last semester\'s as well');
        $this->assertSame($this->spring, (int)ReservationManagement::findReservation(
            reset($lessons)['reservation_id'])['semester_id']);
    }

    public function testATakenTimeIsBlankedAndMustBeAnsweredAgain(): void
    {
        $this->reserve($this->spring, fx_student('Someone', 'Else'), '10:00', 'pending_confirmation');
        $state = ReregistrationManagement::wizardState($this->parent, $this->spring);

        $this->assertSame(['location' => false, 'time' => true],
            ReregistrationManagement::unavailable($state['reregister']['lessons']));
        $this->assertSame([], $state['scheduling']['preferred_days']);
        $this->assertSame([], $state['scheduling']['availability_blocks']);
        $this->assertNotSame('', $state['scheduling']['location_preference']);
        // Even answered with the same day and block, the old slot is gone.
        $state['scheduling']['preferred_days'] = ['Saturday'];
        $state['scheduling']['availability_blocks'] = ['9-11'];
        $this->assertNotSame([], $this->changes($state));
    }

    public function testATeacherWhoLeftMakesTheTimeUnavailable(): void
    {
        SemesterManagement::setLocationTeachers($this->ctx, $this->spring, []);
        $state = ReregistrationManagement::wizardState($this->parent, $this->spring);
        $this->assertTrue(ReregistrationManagement::unavailable($state['reregister']['lessons'])['time']);
    }

    public function testAClosedLocationIsBlanked(): void
    {
        SemesterManagement::setActiveLocations($this->ctx, $this->spring, [fx_second_location_id()]);
        $state = ReregistrationManagement::wizardState($this->parent, $this->spring);
        $this->assertSame(['location' => true, 'time' => false],
            ReregistrationManagement::unavailable($state['reregister']['lessons']));
        $this->assertSame('', $state['scheduling']['location_preference']);
    }

    public function testAChildSeesOnlyThemselfWithTheParentsContactDetails(): void
    {
        $this->sibling('Marco', '11:00');
        $this->assertCount(2, ReregistrationManagement::lessonsForUser($this->parent, $this->spring)['lessons']);
        $state = ReregistrationManagement::wizardState($this->student, $this->spring);
        $this->assertSame(['Lucia'], array_column($state['students'], 'first_name'));
        $this->assertSame($this->parent, $state['reregister']['family_user_id']);
    }

    // ===== What counts as a change =====

    public function testChangesSendTheFamilyToThePreferenceFlow(): void
    {
        $base = ReregistrationManagement::wizardState($this->parent, $this->spring);
        $variants = [];
        $variants['length'] = $base;
        $variants['length']['students'][0]['lesson_length_minutes'] = 60;
        $variants['location'] = $base;
        $variants['location']['scheduling']['location_preference'] = 'Bronx Community College';
        $variants['time'] = $base;
        $variants['time']['scheduling']['availability_blocks'] = ['1-3'];
        $variants['added'] = $base;
        $variants['added']['students'][] = ['first_name' => 'New', 'last_name' => 'Kid', 'instrument' => 'Voice',
            'lesson_length_minutes' => 30, 'guitar_ensemble' => 0];
        foreach ($variants as $name => $state) {
            $this->assertNotSame([], $this->changes($state), $name);
        }

        ReservationManagement::carryForwardFromSemester($this->ctx, $this->spring, $this->fall);
        $state = ReregistrationManagement::wizardState($this->parent, $this->spring);
        $state['students'][0]['lesson_length_minutes'] = 60;
        $leadId = $this->submit($state);
        $this->pay($leadId);
        $lead = LeadManagement::findLead($leadId);
        $this->assertSame('new', $lead['status'], 'waits for staff');
        $this->assertGreaterThan(0, (int)$lead['amount_paid_cents']);
        $this->assertSame('pending_reach_out',
            ReservationManagement::reservationsForStudent($this->student, $this->spring)[0]['status']);
    }

    public function testLeavingASiblingOutDoesNotChangeTheOthers(): void
    {
        $this->sibling('Marco', '11:00');
        $state = ReregistrationManagement::wizardState($this->parent, $this->spring);
        $state['students'] = array_values(array_filter($state['students'], fn($s) => $s['first_name'] === 'Lucia'));
        $state['scheduling'] = ReregistrationManagement::schedulingAnswers(
            ReregistrationManagement::lessonsStillOnForm($state['reregister'], $state['students']));
        $this->assertSame(['9-11'], $state['scheduling']['availability_blocks']);
        $this->assertSame([], $this->changes($state));
    }

    // ===== Paying =====

    public function testUnchangedAndPaidInFullConfirmsThePendingReservation(): void
    {
        $marco = $this->sibling('Marco', '11:00');
        ReservationManagement::carryForwardFromSemester($this->ctx, $this->spring, $this->fall);
        $users = $this->rowCount('users');
        $reservations = $this->rowCount('semester_lesson_reservations');

        $state = ReregistrationManagement::wizardState($this->parent, $this->spring);
        $state['family']['phone'] = '718-555-0199';
        $state['students'][0]['class_of'] = '2034';
        $leadId = $this->submit($state);
        $this->pay($leadId);

        $this->assertSame($users, $this->rowCount('users'), 'nobody is added');
        $this->assertSame($reservations, $this->rowCount('semester_lesson_reservations'));
        foreach ([$this->student, $marco] as $id) {
            $this->assertSame('confirmed', ReservationManagement::reservationsForStudent($id, $this->spring)[0]['status']);
            $this->assertSame(0, Billing::balanceForStudentCents($id), 'paid in full');
        }
        $this->assertSame('converted', LeadManagement::findLead($leadId)['status']);
        $this->assertSame('718-555-0199', UserManagement::findById($this->parent)['cell_phone']);
        $this->assertSame(2034, (int)pdo()->query(
            "SELECT class_of FROM student_profiles WHERE user_id = {$this->student}")->fetchColumn());
        $this->assertSame('mother', pdo()->query(
            "SELECT role FROM parenthood WHERE child_user_id = $marco")->fetchColumn(), 'the parent\'s role is kept');

        $again = ReregistrationManagement::lessonsForUser($this->parent, $this->spring);
        $this->assertSame([], $again['lessons']);
        $this->assertCount(2, $again['registered']);
    }

    public function testConfirmsEvenWhenStaffHaveNotPrepopulated(): void
    {
        $this->pay($this->submit(ReregistrationManagement::wizardState($this->parent, $this->spring)));
        $reservations = ReservationManagement::reservationsForStudent($this->student, $this->spring);
        $this->assertCount(1, $reservations);
        $this->assertSame('confirmed', $reservations[0]['status']);
        $this->assertSame('10:00:00', $reservations[0]['start_time']);
    }

    public function testAnAdultStudentReregistersThemself(): void
    {
        $adult = fx_student('Alma', 'Diaz');
        UserManagement::updateProfile($this->ctx, $adult, ['email' => 'alma@example.org', 'cell_phone' => '718-555-0123',
            'address_street_1' => '1 Main', 'address_city' => 'Bronx', 'address_state' => 'NY', 'address_zip' => '10451']);
        InstrumentCatalog::addStudentInstruments($this->ctx, $adult, [LeadManagement::instrumentIdForChoice('Voice')]);
        $this->reserve($this->fall, $adult, '13:00', 'confirmed');

        $this->pay($this->submit(ReregistrationManagement::wizardState($adult, $this->spring)));

        $this->assertSame('confirmed', ReservationManagement::reservationsForStudent($adult, $this->spring)[0]['status']);
        $this->assertFalse(StudentTeacherManagement::isParentOf($adult, $adult));
        $this->assertSame(0, Billing::balanceForStudentCents($adult));
    }

    public function testInstallmentsWaitForStaffWhoConfirmTheSameReservation(): void
    {
        ReservationManagement::carryForwardFromSemester($this->ctx, $this->spring, $this->fall);
        $leadId = $this->submit(ReregistrationManagement::wizardState($this->parent, $this->spring), true);
        $this->pay($leadId);
        $held = ReservationManagement::reservationsForStudent($this->student, $this->spring)[0];
        $this->assertSame('pending_reach_out', $held['status']);

        $leadStudent = LeadManagement::studentsForLead($leadId)[0];
        $slot = ReregistrationManagement::keptSlotFor(LeadManagement::findLead($leadId), $leadStudent, $this->spring);
        LeadManagement::convertLead($this->ctx, $leadId, ['students' => [(int)$leadStudent['id'] => ['reservation' => $slot]]]);
        $after = ReservationManagement::reservationsForStudent($this->student, $this->spring);
        $this->assertCount(1, $after);
        $this->assertSame((int)$held['id'], (int)$after[0]['id']);
        $this->assertSame('confirmed', $after[0]['status']);
        $this->assertSame(15000, Billing::balanceForStudentCents($this->student), 'second half of tuition');
    }

    public function testATimeTakenBeforePaymentKeepsTheMoneyAndTellsStaff(): void
    {
        $leadId = $this->submit(ReregistrationManagement::wizardState($this->parent, $this->spring));
        $this->reserve($this->spring, fx_student('Someone', 'Else'), '10:00', 'pending_confirmation');
        $this->pay($leadId);

        $lead = LeadManagement::findLead($leadId);
        $this->assertSame('new', $lead['status']);
        $this->assertGreaterThan(0, (int)$lead['amount_paid_cents']);
        $this->assertSame([], ReservationManagement::reservationsForStudent($this->student, $this->spring));
        $this->assertStringContainsString('could not be confirmed', LeadManagement::notesForLead($leadId)[0]['body']);
    }

    public function testStaffMoveAChangedFamilysReservationRatherThanAddingOne(): void
    {
        ReservationManagement::carryForwardFromSemester($this->ctx, $this->spring, $this->fall);
        $state = ReregistrationManagement::wizardState($this->parent, $this->spring);
        $state['scheduling']['availability_blocks'] = ['1-3'];
        // An "added" student who is already the family's child is that child.
        $marco = fx_student('Marco', 'Ramos');
        StudentTeacherManagement::linkParentChild($this->ctx, $this->parent, $marco);
        $state['students'][] = ['first_name' => ' marco', 'last_name' => 'Ramos', 'class_of' => '', 'instrument' => 'Violin',
            'lesson_length_minutes' => 30, 'guitar_ensemble' => 0];
        $leadId = $this->submit($state);
        $users = $this->rowCount('users');

        $students = LeadManagement::studentsForLead($leadId);
        $this->assertSame($marco, (int)$students[1]['existing_student_user_id']);
        $slot = fn(string $time) => ['reservation' => ['teacher_user_id' => $this->teacher, 'location_id' => $this->locationId,
            'day_of_week' => $this->day, 'start_time' => $time, 'duration_minutes' => 30]];
        LeadManagement::convertLead($this->ctx, $leadId, ['students' => [
            (int)$students[0]['id'] => $slot('13:00'), (int)$students[1]['id'] => $slot('14:00')]]);

        $this->assertSame($users, $this->rowCount('users'));
        $mine = ReservationManagement::reservationsForStudent($this->student, $this->spring);
        $this->assertCount(1, $mine);
        $this->assertSame('13:00:00', $mine[0]['start_time']);
        $this->assertSame('pending_confirmation', $mine[0]['status']);
    }

    public function testTheApiCanConvertAFamilyKeepingTheSlotTheyHold(): void
    {
        ReservationManagement::carryForwardFromSemester($this->ctx, $this->spring, $this->fall);
        $leadId = $this->submit(ReregistrationManagement::wizardState($this->parent, $this->spring));
        $leadStudent = LeadManagement::studentsForLead($leadId)[0];
        $slot = ReregistrationManagement::keptSlotFor(LeadManagement::findLead($leadId), $leadStudent, $this->spring);
        $options = ['students' => [(int)$leadStudent['id'] => ['reservation' => $slot]]];

        $review = LeadManagement::conversionReview($leadId, $options);
        $this->assertNull($review['slot_conflict'], 'their own reservation is not a clash');
        $this->assertSame($this->parent, $review['parent']['adopts_existing_user_id']);
        $this->assertSame($this->student, $review['students'][0]['updates_existing_user_id']);

        LeadManagement::convertLeadReviewed($this->ctx, $leadId, $options, 0);
        $mine = ReservationManagement::reservationsForStudent($this->student, $this->spring);
        $this->assertCount(1, $mine);
        $this->assertSame('pending_confirmation', $mine[0]['status']);
    }

    public function testAnUnpaidReregistrationIsRewrittenNotRepeated(): void
    {
        $leadId = $this->submit(ReregistrationManagement::wizardState($this->parent, $this->spring));
        $state = ReregistrationManagement::wizardState($this->parent, $this->spring);
        $this->assertSame($leadId, $state['lead_id']);
        $this->assertSame($leadId, $this->submit($state));
        $this->assertSame(1, $this->rowCount('leads'));
    }

    public function testOpenSemesterMustNotHaveEnded(): void
    {
        $this->assertSame($this->spring, (int)ReregistrationManagement::openSemester('2030-12-25')['id']);
        $this->assertNull(ReregistrationManagement::openSemester('2031-12-25'));
    }
}
