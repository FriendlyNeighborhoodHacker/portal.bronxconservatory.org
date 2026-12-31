<?php
// Convert a lead into live data: a validation-style preview (what will be
// created vs. adopted vs. already done) over a form for the admin's
// judgment calls — real instrument per student, optional date of birth,
// optional reservation placement, and where the Stripe payment lands.
// Commits via lead_convert_eval.php -> LeadManagement::convertLead.
//
// Placement is picked off the semester schedule rather than typed, so the
// admin sees the teacher's existing week before choosing and cannot book a
// slot that is already taken.
require_once __DIR__ . '/lead_ui.php';
require_once __DIR__ . '/reservation_picker_modal.php';
require_once __DIR__ . '/../lib/UserManagement.php';
require_once __DIR__ . '/../lib/StudentTeacherManagement.php';
require_once __DIR__ . '/../lib/InstrumentCatalog.php';
require_once __DIR__ . '/../lib/SemesterManagement.php';
require_once __DIR__ . '/../lib/ScheduleGridData.php';
require_once __DIR__ . '/../lib/ReregistrationManagement.php';
Application::init();
require_admin();

$leadId = (int)($_GET['id'] ?? 0);
$lead = LeadManagement::findLead($leadId);
if (!$lead) {
    http_response_code(404);
    die('Lead not found');
}
$students = LeadManagement::studentsForLead($leadId);
$instruments = InstrumentCatalog::all();

$isReregistration = !empty($lead['reregistering_family_user_id']);
$existingParent = $isReregistration
    ? UserManagement::findById((int)$lead['reregistering_family_user_id'])
    : UserManagement::findByEmailAnyState((string)$lead['email']);

$flashError = $_SESSION['lead_flash_error'] ?? null;
unset($_SESSION['lead_flash_error']);
$old = $_SESSION['lead_convert_old'] ?? [];
unset($_SESSION['lead_convert_old']);

// The semester the reservations go into is the admin's choice (the picker
// above the students). It defaults to the lead's own semester, else the one
// open for registration — not whichever semester the admin last worked in.
$defaultSemesterId = lead_convert_default_semester_id($lead);
$semesterId = (int)($_GET['semester_id'] ?? $old['semester_id'] ?? 0) ?: (int)$defaultSemesterId;
$semester = $semesterId ? SemesterManagement::find($semesterId) : null;
if (!$semester && $defaultSemesterId) {
    $semester = SemesterManagement::find($defaultSemesterId);
}
$semesterChoices = SemesterManagement::currentAndFutureSemesters();
if ($semester && !in_array((int)$semester['id'], array_map(fn($s) => (int)$s['id'], $semesterChoices), true)) {
    $semesterChoices[] = $semester;
}
// Picks belong to one semester's grid; a failed submit's picks are only
// restored when the page is showing the semester they were made in.
if ($old && (int)($old['semester_id'] ?? 0) !== (int)($semester['id'] ?? 0)) {
    $old = [];
}

// The same weekly grid the Semester Schedule draws, reused as a slot picker.
$grid = $semester ? ScheduleGridData::semesterWeeklyGrid((int)$semester['id']) : null;
$canPlace = $grid && $grid['columns'];

$paid = (int)$lead['amount_paid_cents'] > 0;

// What the family asked for, shown above each student's reservation so the
// slot is chosen with their wishes in view. Only the parts they answered.
$preferenceBits = [];
if (trim((string)($lead['location_preference'] ?? '')) !== '') {
    $preferenceBits[] = 'location: ' . trim((string)$lead['location_preference']);
}
$preferredDays = json_decode((string)($lead['preferred_days'] ?? '[]'), true) ?: [];
if ($preferredDays) {
    $preferenceBits[] = 'days: ' . implode(', ', array_map('strval', $preferredDays));
}
$preferredTimes = json_decode((string)($lead['availability_blocks'] ?? '[]'), true) ?: [];
if ($preferredTimes) {
    $preferenceBits[] = 'times: ' . implode(', ', array_map(
        static fn($block) => LeadManagement::AVAILABILITY_BLOCKS[$block] ?? (string)$block, $preferredTimes
    ));
}
$schedulingNotes = trim((string)($lead['scheduling_notes'] ?? ''));

header_html('Convert lead — ' . $lead['parent_first_name'] . ' ' . $lead['parent_last_name'], ['wide' => true]);
?>

<h2>Convert — <?=h($lead['parent_first_name'] . ' ' . $lead['parent_last_name'])?> family
  <?=lead_paid_badge_html($lead)?></h2>
<p class="small"><?=h(lead_students_summary($students))?> ·
  wants <?=h($lead['location_preference'] ?: 'any location')?> ·
  <?=h(implode(', ', json_decode((string)$lead['preferred_days'], true) ?: []) ?: 'any day')?></p>

<?php if ($flashError): ?><p class="error"><?=h($flashError)?></p><?php endif; ?>

<div class="card" style="overflow-x:auto;">
  <table class="list">
    <thead><tr><th>Who</th><th>What will happen</th></tr></thead>
    <tbody>
      <tr>
        <td><strong><?=h($lead['parent_first_name'] . ' ' . $lead['parent_last_name'])?></strong> (parent)</td>
        <td class="small">
          <?php if ($isReregistration && $existingParent): ?>
            <span class="status-pending">Updates the existing account of
              <?=h($existingParent['first_name'] . ' ' . $existingParent['last_name'])?></span> with the name, phone and address they gave.
          <?php elseif ($existingParent): ?>
            <span class="status-pending">Adopts the existing account of
              <?=h($existingParent['first_name'] . ' ' . $existingParent['last_name'])?>
              (<?=h($lead['email'])?>)</span> — phone/address are filled in, nothing is overwritten with blanks.
          <?php else: ?>
            <span class="status-verified">Creates a new parent account</span> for <?=h($lead['email'])?> (no login until invited).
          <?php endif; ?>
        </td>
      </tr>
      <?php foreach ($students as $student): ?>
      <tr>
        <td><?=h($student['first_name'] . ' ' . $student['last_name'])?> (student)</td>
        <td class="small">
          <?php if (!empty($student['converted_student_user_id'])): ?>
            <span class="small">Already converted — no change.</span>
          <?php elseif (!empty($student['existing_student_user_id'])): ?>
            <span class="status-pending">Updates the existing student</span> — no new student is created.
          <?php else: ?>
            <span class="status-verified">Creates the student</span> with profile, instrument, and parent link.
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if ($paid): ?>
      <tr>
        <td>Payment (<?=h(lead_dollars((int)$lead['amount_paid_cents']))?>)</td>
        <td class="small"><span class="status-verified">Applied to the students' charges</span>
          as a Stripe payment credit (never recorded twice). A student given a time below is confirmed and
          charged; where anything left over goes is described at the bottom of this page.</td>
      </tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<?php if (count($semesterChoices) > 1): ?>
<form method="get" action="/admin/lead_convert.php" class="card">
  <input type="hidden" name="id" value="<?=$leadId?>">
  <label>Semester for the reservation<?=count($students) === 1 ? '' : 's'?>
    <select name="semester_id" onchange="this.form.submit()">
      <?php foreach ($semesterChoices as $choice): ?>
      <option value="<?=(int)$choice['id']?>"<?=$semester && (int)$choice['id'] === (int)$semester['id'] ? ' selected' : ''?>><?=h(SemesterManagement::label($choice))?><?=
          (int)$choice['id'] === (int)Settings::registrationSemesterId() ? ' (open for registration)' : ''?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <p class="small">Changing the semester reloads this page with that semester&rsquo;s schedule, and clears any time already chosen below.</p>
</form>
<?php endif; ?>

<form method="post" action="/admin/lead_convert_eval.php" class="stack">
  <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
  <input type="hidden" name="lead_id" value="<?=$leadId?>">
  <input type="hidden" name="semester_id" value="<?=(int)($semester['id'] ?? 0)?>">

  <?php $claimedReservationIds = []; ?>
  <?php foreach ($students as $student): ?>
    <?php
      $lsId = (int)$student['id'];
      $alreadyConverted = !empty($student['converted_student_user_id']);
      $defaultInstrumentId = LeadManagement::defaultInstrumentIdForLeadStudent($student);
      $oldRow = (array)($old['students'][$lsId] ?? []);
      // A returning student's place: the reservation they hold this semester,
      // and, when the family kept their lessons, that slot already picked.
      $held = $semester ? ReregistrationManagement::reservationHeldFor($student, (int)$semester['id'], $claimedReservationIds) : null;
      if ($held) {
          $claimedReservationIds[] = (int)$held['id'];
      }
      $keptSlot = $semester && !$old ? ReregistrationManagement::keptSlotFor(
          $lead, $student, (int)$semester['id'], $held ? array_diff($claimedReservationIds, [(int)$held['id']]) : $claimedReservationIds) : null;
      if ($keptSlot) {
          $oldRow = [
              'res_teacher_user_id' => $keptSlot['teacher_user_id'], 'res_location_id' => $keptSlot['location_id'],
              'res_day' => $keptSlot['day_of_week'], 'res_start_time' => $keptSlot['start_time'],
              'res_duration' => $keptSlot['duration_minutes'],
          ];
      }
      $isCelloBass = $student['instrument'] === 'Cello/Bass';
      // An inquiry lead student has no lesson length yet; 30 is the house default.
      $defaultDuration = (int)($student['lesson_length_minutes'] ?? 0) ?: 30;
    ?>
    <fieldset class="card stack">
      <legend style="font-weight:700;"><?=h($student['first_name'] . ' ' . $student['last_name'])?>
        <span class="small">(<?=h(lead_student_wants($student))?>)</span></legend>
      <?php if ($alreadyConverted): ?>
        <p class="small">Already converted — nothing more to choose here.</p>
      <?php else: ?>
      <div class="grid-2">
        <label>Instrument<?=$isCelloBass ? ' — they chose "Cello/Bass", pick which' : ''?>
          <select name="students[<?=$lsId?>][instrument_id]">
            <?php foreach ($instruments as $instrument): ?>
            <option value="<?=(int)$instrument['id']?>"<?=
                (int)($oldRow['instrument_id'] ?? $defaultInstrumentId) === (int)$instrument['id'] ? ' selected' : ''
            ?>><?=h($instrument['name'])?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Date of birth (optional)
          <input type="date" name="students[<?=$lsId?>][date_of_birth]" value="<?=h($oldRow['date_of_birth'] ?? '')?>">
          <?php if ($student['class_of']): ?>
            <span class="small">They gave Class of <?=h($student['class_of'])?>. If you leave this blank, an
            approximate birthdate (<?=h(date('F j, Y', strtotime(StudentTeacherManagement::approximateBirthdateForClassOf((int)$student['class_of']))))?>)
            is stored, marked as approximate, so the student lands in the right class.</span>
          <?php endif; ?>
        </label>
      </div>

      <?php if ($canPlace): ?>
      <?php
        // Repopulate the pick after a failed submit — the form must never
        // make an admin choose the same slot twice.
        $pickedColumn = !empty($oldRow['res_teacher_user_id']) && !empty($oldRow['res_location_id'])
            ? reservation_pick_column($grid['columns'], (int)$oldRow['res_location_id'], (int)$oldRow['res_teacher_user_id'])
            : null;
        $pickedSummary = ($pickedColumn && !empty($oldRow['res_start_time']))
            ? reservation_pick_summary(
                $pickedColumn,
                (int)($oldRow['res_day'] ?? 0),
                (string)$oldRow['res_start_time'],
                (int)($oldRow['res_duration'] ?? 0) ?: $defaultDuration
            )
            : '';
      ?>
      <input type="hidden" id="pick<?=$lsId?>_loc" name="students[<?=$lsId?>][res_location_id]" value="<?=h($oldRow['res_location_id'] ?? '')?>">
      <input type="hidden" id="pick<?=$lsId?>_teacher" name="students[<?=$lsId?>][res_teacher_user_id]" value="<?=h($oldRow['res_teacher_user_id'] ?? '')?>">
      <input type="hidden" id="pick<?=$lsId?>_day" name="students[<?=$lsId?>][res_day]" value="<?=h($oldRow['res_day'] ?? '')?>">
      <input type="hidden" id="pick<?=$lsId?>_time" name="students[<?=$lsId?>][res_start_time]" value="<?=h($oldRow['res_start_time'] ?? '')?>">
      <input type="hidden" id="pick<?=$lsId?>_dur" name="students[<?=$lsId?>][res_duration]" value="<?=h($oldRow['res_duration'] ?? '')?>">

      <div>
        <?php if ($preferenceBits || $schedulingNotes !== ''): ?>
        <p class="small" style="margin-bottom:6px;"><em>Family prefers
          <?=h($preferenceBits ? implode(' · ', $preferenceBits) : '(see note)')?><?php
          if ($schedulingNotes !== ''): ?> — &ldquo;<?=h($schedulingNotes)?>&rdquo;<?php endif; ?></em></p>
        <?php endif; ?>
        <p class="small" style="margin-bottom:6px;">Reservation<?=$semester ? ' in ' . h(SemesterManagement::label($semester)) : ''?>:
          <strong id="pick<?=$lsId?>_summary"><?=h($pickedSummary !== ''
              ? $pickedSummary
              : 'not placed — convert now and place them from the Schedule later')?></strong>
          <a href="#" data-pick-clear data-lead-student-id="<?=$lsId?>" id="pick<?=$lsId?>_clear"
             class="small<?=$pickedSummary !== '' ? '' : ' hidden'?>">Clear</a>
        </p>
        <?php if ($held): ?>
        <p class="small" style="margin-bottom:6px;">Holds <?=h(ReservationManagement::DAY_LABELS[(int)$held['day_of_week']]
            . ' ' . date('g:i a', strtotime((string)$held['start_time'])) . ' with '
            . $held['teacher_first_name'] . ' ' . $held['teacher_last_name'] . ', ' . $held['location_name']
            . ' (' . str_replace('_', ' ', (string)$held['status']) . ')')?>. Choosing a time moves this
          reservation; it does not add a second one.</p>
        <?php endif; ?>
        <?php // The button names the chosen slot, so a pick is obvious at a glance. ?>
        <button type="button" class="button" data-pick-slot id="pick<?=$lsId?>_button"
                data-lead-student-id="<?=$lsId?>"
                data-student-name="<?=h($student['first_name'] . ' ' . $student['last_name'])?>"
                data-default-duration="<?=$defaultDuration?>"><?=$pickedSummary !== ''
                    ? h($pickedSummary) . ' (CHANGE)' : 'Choose a time…'?></button>
      </div>
      <?php // Shown only while a time is chosen; the picker toggles it. ?>
      <p id="pick<?=$lsId?>_note" class="flash<?=$pickedSummary !== '' ? '' : ' hidden'?>" style="margin-top:8px;">
        <?php if ($paid): ?>
        This family has already paid <?=h(lead_dollars((int)$lead['amount_paid_cents']))?>, so converting this lead will
        create a <strong>confirmed</strong> reservation for this time<?=$semester ? ' in ' . h(SemesterManagement::label($semester)) : ''?>,
        post the semester&rsquo;s charges to the student&rsquo;s account, and apply the payment against them.
        Anything not covered by the payment is left as a balance.
        <?php else: ?>
        Converting this lead will create a reservation for this time<?=$semester ? ' in ' . h(SemesterManagement::label($semester)) : ''?> with a
        <strong>&ldquo;pending confirmation&rdquo;</strong> status. It will <strong>not</strong> charge
        anything to the user&rsquo;s account until the reservation is confirmed.
        <?php endif; ?></p>
      <?php else: ?>
      <p class="small">No semester schedule to place into<?=$semester ? ' (no teachers are assigned to locations yet)' : ''?> —
        convert now and place them from the Schedule grid later.</p>
      <?php endif; ?>
      <?php endif; ?>
    </fieldset>
  <?php endforeach; ?>

  <?php if ($paid): ?>
  <?php
    // Where payment that no confirmed charge uses will go: an only child's
    // own account, or — in a family with more than one child — the parent's.
    $familyChildCount = count($students);
    if ($existingParent) {
        $convertedIds = array_filter(array_map(fn($s) => (int)($s['converted_student_user_id'] ?? 0), $students));
        foreach (StudentTeacherManagement::childrenOfParent((int)$existingParent['id']) as $existingChild) {
            if (!in_array((int)$existingChild['id'], $convertedIds, true)) {
                $familyChildCount++;
            }
        }
    }
  ?>
  <div class="card">
    <p class="small" style="margin:0;">Any of the <?=h(lead_dollars((int)$lead['amount_paid_cents']))?> payment not used by
      confirmed charges
      <?php if ($familyChildCount > 1): ?>
        is held as a <strong>parent credit</strong> on <?=h($lead['parent_first_name'] . ' ' . $lead['parent_last_name'])?>&rsquo;s
        account. It is used automatically the next time any of their children is charged.
      <?php else: ?>
        stays on <strong><?=h($students[0]['first_name'] . ' ' . $students[0]['last_name'])?></strong>&rsquo;s account as a credit.
      <?php endif; ?></p>
  </div>
  <?php endif; ?>

  <div class="actions">
    <button type="submit" class="btn-cta">Convert Lead</button>
    <a class="button" href="/admin/lead.php?id=<?=$leadId?>">Cancel</a>
  </div>
</form>

<?php if ($canPlace) { render_reservation_picker_modal((int)$semester['id'], $grid); } ?>

<?php footer_html(); ?>
