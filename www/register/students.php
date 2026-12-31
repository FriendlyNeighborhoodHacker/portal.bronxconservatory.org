<?php
// Registration wizard step 2: students + scheduling preferences. All buttons
// (add/remove student, back, continue) post to students_eval.php so answers
// survive without JavaScript.
require_once __DIR__ . '/register_ui.php';
Application::init();
$semester = registration_require_open();
$state = registration_require_step(2);

$error = registration_flash_error();
$students = array_values((array)$state['students']) ?: [[]];
$scheduling = (array)$state['scheduling'];

$dollars = fn(int $c) => registration_money($c);

// Tuition follows the address from step 1 — and online lessons are always
// at the non-resident / online rate, so a Bronx family's prices on this page
// change when they pick Online Lessons (the script at the bottom).
$twoRates = SemesterManagement::hasNonresidentPricing($semester);
$isResident = registration_is_bronx_resident($state);
$isOnline = LeadManagement::wantsOnlineLessons($scheduling);
$nonresident = $twoRates && registration_uses_nonresident_pricing($state);
$family = (array)$state['family'];
$addressLabel = trim(($family['address_city'] ?? '') . ' ' . ($family['address_zip'] ?? ''));
// The element's text in both rates, for the script to swap between. On an
// <option> the whole label goes in (markup inside an option is dropped).
$priceAttrs = fn(int $resident, int $other, string $before = '', string $after = '') =>
    ' data-rate-price data-price-resident="' . h($before . $dollars($resident) . $after)
    . '" data-price-nonresident="' . h($before . $dollars($other) . $after) . '"';
$fee = fn(int $minutes, bool $other) => SemesterManagement::lessonFeeCents($semester, $minutes, $other);
$ensembleFee = fn(bool $other) => SemesterManagement::guitarEnsembleFeeCents($semester, $other);

// Re-registering: the lessons being renewed, and which answers about them are
// no longer on offer. Those start blank, and must be answered again.
$reregister = $state['reregister'] ?? null;
$lessons = $reregister ? ReregistrationManagement::lessonsStillOnForm($reregister, $students) : [];
$unavailable = ReregistrationManagement::unavailable($lessons);
$goneLocations = [];
$locationChoices = [];
$dayChoices = ['Saturday', 'Tuesday', 'Thursday'];
foreach ($lessons as $lesson) {
    if (!$lesson['location_available']) {
        $goneLocations[] = $lesson['is_online'] ? LeadManagement::ONLINE_LOCATION_PREFERENCE : $lesson['location_name'];
    } elseif (!$lesson['is_online']
        && !in_array($lesson['location_name'], ['Bronx Community College', 'Access Bronx Charter School'], true)) {
        $locationChoices[$lesson['location_name']] = $lesson['location_name'];
    }
    if (!$lesson['is_online'] && $lesson['time_available']) {
        $dayChoices[] = ReservationManagement::DAY_LABELS[$lesson['day_of_week']];
    }
}
$dayChoices = array_unique($dayChoices);
if ($lessons && ReregistrationManagement::schedulingAnswers($lessons)['location_preference'] === ReregistrationManagement::SAME_LOCATIONS) {
    $locationChoices[ReregistrationManagement::SAME_LOCATIONS] = 'Keep each student at the location they have now';
}
$locationAttrs = fn(string $value) =>
    (($scheduling['location_preference'] ?? '') === $value ? ' checked' : '')
    . (in_array($value, $goneLocations, true) ? ' disabled' : '');

ApplicationUI::minimalHeaderHtml(registration_verb($state) . ' — Students');
?>
<div style="max-width:720px;margin:0 auto;">
  <h1><?=$reregister ? 'Re-register: ' : ''?>Lesson Preferences</h1>
  <?=registration_steps_html(2)?>

  <?php if ($error): ?><p class="error"><?=h($error)?></p><?php endif; ?>

  <form method="post" action="/register/students_eval.php" class="stack">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">

    <?php if ($twoRates): ?>
    <p class="flash">Based on your address (<?=h($addressLabel)?>),
      <?php if ($isResident): ?>
        <strong>Bronx-resident tuition</strong> applies for in-person lessons. Online lessons are at the
        non-resident / online tuition.
      <?php else: ?>
        <strong>non-resident tuition</strong> applies.
      <?php endif; ?>
      <a href="/register/family.php">Change address</a></p>
    <?php endif; ?>

    <?php if (registration_fee_waived($state, $semester)): ?>
    <p class="flash">Welcome back! Your family has already paid the <?=h(registration_semester_label($semester))?>
      registration fee (<?=$dollars(SemesterManagement::registrationFeeCents($semester))?>, one per family per semester),
      so it is <strong>waived</strong> for this registration.</p>
    <?php endif; ?>

    <h3>Student Information</h3>
    <?php if ($reregister): ?>
    <p class="small">Leave everything as it is to keep the same lessons. If a student is not coming back,
      remove them.</p>
    <?php else: ?>
    <p class="small">Please tell us about the student(s) who will be studying.</p>
    <?php endif; ?>

    <?php foreach ($students as $i => $student): ?>
    <?php $lesson = $lessons[$student['lesson_key'] ?? ''] ?? null; ?>
    <fieldset class="card stack" style="position:relative;">
      <?php if ($lesson): ?><input type="hidden" name="students[<?=$i?>][lesson_key]" value="<?=h($lesson['key'])?>"><?php endif; ?>
      <legend style="font-weight:700;">Student <?=$i + 1?></legend>
      <?php if (count($students) > 1): ?>
        <button type="submit" name="action" value="remove:<?=$i?>" class="btn-outline"
          style="position:absolute;top:8px;right:8px;padding:2px 10px;font-size:13px;">Remove</button>
      <?php endif; ?>
      <?php if ($lesson): ?>
      <p class="small" style="margin:0;">Current lesson: <strong><?=h(ReregistrationManagement::lessonTimeLabel($lesson))?></strong>
        · <?=h($lesson['location_name'])?> · with <?=h($lesson['teacher_name'])?></p>
      <?php endif; ?>
      <div class="grid-2">
        <label>First name
          <input type="text" name="students[<?=$i?>][first_name]" value="<?=h($student['first_name'] ?? '')?>">
        </label>
        <label>Last name
          <input type="text" name="students[<?=$i?>][last_name]" value="<?=h($student['last_name'] ?? '')?>">
        </label>
        <label>Class of <span class="small">(graduation year, optional)</span>
          <input type="number" name="students[<?=$i?>][class_of]" min="1900" max="2200" step="1"
            placeholder="<?=(int)date('Y') + 6?>" value="<?=h($student['class_of'] ?? '')?>">
        </label>
        <label>Instrument
          <select name="students[<?=$i?>][instrument]">
            <option value="">Choose…</option>
            <?php foreach (LeadManagement::INSTRUMENT_CHOICES as $choice): ?>
            <option value="<?=h($choice)?>"<?=($student['instrument'] ?? '') === $choice ? ' selected' : ''?>><?=h($choice)?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <?php $askLength = $lesson && empty($student['lesson_length_minutes']); ?>
        <label>Lesson length
          <?=registration_availability_changed_html($askLength)?>
          <select name="students[<?=$i?>][lesson_length_minutes]">
            <?php if ($askLength): ?><option value="">Choose…</option><?php endif; ?>
            <option value="30"<?=(int)($student['lesson_length_minutes'] ?? 30) === 30 ? ' selected' : ''?><?=$priceAttrs($fee(30, false), $fee(30, true), '30 minutes (', '/semester)')?>>30 minutes (<?=$dollars($fee(30, $nonresident))?>/semester)</option>
            <option value="60"<?=(int)($student['lesson_length_minutes'] ?? 0) === 60 ? ' selected' : ''?><?=$priceAttrs($fee(60, false), $fee(60, true), '60 minutes (', '/semester)')?>>60 minutes (<?=$dollars($fee(60, $nonresident))?>/semester)</option>
          </select>
        </label>
      </div>
      <label class="inline">
        <input type="checkbox" name="students[<?=$i?>][guitar_ensemble]" value="1"<?=!empty($student['guitar_ensemble']) ? ' checked' : ''?>>
        Also interested in the 30-minute Guitar Ensemble (<span<?=$priceAttrs($ensembleFee(false), $ensembleFee(true))?>><?=$dollars($ensembleFee($nonresident))?></span>/semester)
      </label>
    </fieldset>
    <?php endforeach; ?>

    <div>
      <button type="submit" name="action" value="add" class="btn-outline">+ Add another student</button>
    </div>

    <h3>Location Preference</h3>
    <p class="form-question" id="q-location">Bronx Conservatory of Music has two locations,
      and also teaches online. Please indicate your preference here.
      <span class="small">PLEASE NOTE: if you want a weekday afternoon, select
      Access Bronx Charter Elementary School.</span></p>
    <?=registration_availability_changed_html($unavailable['location'] && ($scheduling['location_preference'] ?? '') === '')?>
    <div class="choice-list choice-indent" role="radiogroup" aria-labelledby="q-location">
      <label class="inline">
        <input type="radio" name="location_preference" value="Bronx Community College"<?=$locationAttrs('Bronx Community College')?>>
        <span><strong>Bronx Community College</strong>, 200 Hall of Fame Terrace (ample parking) —
          Saturdays 9:00am–6:00pm <em>(Saturdays only)</em></span>
      </label>
      <label class="inline">
        <input type="radio" name="location_preference" value="Access Bronx Charter School"<?=$locationAttrs('Access Bronx Charter School')?>>
        <span><strong>Access Bronx Charter Elementary School</strong>, 388 Willis Ave —
          Saturdays 9:00am–2:00pm; Tuesdays and Thursdays 3:00pm–6:00pm</span>
      </label>
      <?php foreach ($locationChoices as $value => $label): ?>
      <label class="inline">
        <input type="radio" name="location_preference" value="<?=h($value)?>"<?=$locationAttrs((string)$value)?>>
        <span><strong><?=h($label)?></strong></span>
      </label>
      <?php endforeach; ?>
      <label class="inline">
        <input type="radio" name="location_preference" value="<?=h(LeadManagement::ONLINE_LOCATION_PREFERENCE)?>"<?=$locationAttrs(LeadManagement::ONLINE_LOCATION_PREFERENCE)?>>
        <span><strong>Online Lessons</strong> — we will contact you to arrange a day and time<?php
          if ($twoRates && $isResident): ?> <em>(non-resident / online tuition applies)</em><?php endif; ?></span>
      </label>
    </div>

    <?php // Day and time are not asked for online lessons; the script hides this block. ?>
    <div id="inPersonScheduling" class="stack<?=$isOnline ? ' hidden' : ''?>">
    <?php if ($lessons && !$unavailable['time']): ?>
    <p class="flash">The day and times below are the ones your current lessons fall in. Leave them as they are to keep
      your exact lesson times.</p>
    <?php endif; ?>
    <h3>Preferred Day(s)</h3>
    <?=registration_availability_changed_html($unavailable['time'] && empty($scheduling['preferred_days']))?>
    <div class="choice-grid">
      <?php foreach ($dayChoices as $day): ?>
      <label class="inline">
        <input type="checkbox" name="preferred_days[]" value="<?=$day?>"<?=in_array($day, (array)($scheduling['preferred_days'] ?? []), true) ? ' checked' : ''?>>
        <?=$day?>
      </label>
      <?php endforeach; ?>
    </div>

    <h3>Scheduling Information</h3>
    <p>Please check ALL boxes representing (in whole or in part) times that you are able to
      attend BCM.
      <span class="small">Please note that studios fill quickly, and while we take this
      information into consideration, preferred times are not always available.</span></p>
    <p class="form-question" id="q-availability">Check All That Apply <span class="required">*</span></p>
    <?=registration_availability_changed_html($unavailable['time'] && empty($scheduling['availability_blocks']))?>
    <div class="choice-list" role="group" aria-labelledby="q-availability">
      <?php foreach (LeadManagement::AVAILABILITY_BLOCKS as $value => $label): ?>
      <label class="inline">
        <input type="checkbox" name="availability_blocks[]" value="<?=h($value)?>"<?=in_array($value, (array)($scheduling['availability_blocks'] ?? []), true) ? ' checked' : ''?>>
        <?=h($label)?>
      </label>
      <?php endforeach; ?>
    </div>
    </div>

    <h3>Additional Information</h3>
    <label><span class="label-prose">Are you only available Thursdays after 4:00? Need to leave
      by 10:30 on Saturday? Please use this (optional) space to let us know any particular
      constraints/requests that you have, or further clarify the info given above.</span>
      <textarea name="scheduling_notes" rows="3"><?=h($scheduling['notes'] ?? '')?></textarea>
    </label>

    <div class="card">
      <h3 style="margin-top:0;">Recital &amp; Logistics Fee</h3>
      <p class="small">A <?=$dollars(SemesterManagement::recitalFeeCents($semester))?> per lesson block, per student, per semester fee will be
        added at registration. This is not <?=$dollars(SemesterManagement::recitalFeeCents($semester))?> per individual lesson, but a one-time
        fee per subject.</p>
      <p class="small">Examples:<br>
        • 1 student taking piano = <?=$dollars(SemesterManagement::recitalFeeCents($semester))?> total<br>
        • 1 student taking both piano &amp; violin = <?=$dollars(2 * SemesterManagement::recitalFeeCents($semester))?> total<br>
        • 2 siblings taking 1 lesson each = <?=$dollars(2 * SemesterManagement::recitalFeeCents($semester))?> total<br>
        • 3 siblings taking 1 lesson each = <?=$dollars(3 * SemesterManagement::recitalFeeCents($semester))?>.</p>
      <p class="small">This supports recital venue costs, accompanists, program printing, and
        other logistical fees. Thank you for helping us provide high-quality performance
        experiences!</p>
    </div>

    <div class="actions">
      <button type="submit" name="action" value="back" class="btn-outline">Back</button>
      <button type="submit" name="action" value="next" class="btn-cta">Continue</button>
    </div>
  </form>
</div>
<script>
// Online Lessons: hide the day and time questions, and show the non-resident /
// online prices (a family outside the Bronx is already on them).
(function () {
  var online = <?=json_encode(LeadManagement::ONLINE_LOCATION_PREFERENCE)?>;
  var alwaysNonresident = <?=json_encode($twoRates && !$isResident)?>;
  var twoRates = <?=json_encode($twoRates)?>;
  // Location → day → open time blocks; a location not listed limits nothing.
  var locationBlocks = <?=json_encode(LeadManagement::locationBlocks())?>;
  var block = document.getElementById('inPersonScheduling');
  var radios = document.querySelectorAll('input[name="location_preference"]');
  function refresh() {
    var checked = document.querySelector('input[name="location_preference"]:checked');
    var isOnline = !!checked && checked.value === online;
    block.classList.toggle('hidden', isOnline);
    // Only the days the chosen location teaches can be picked, and only the
    // times it is open on the chosen days (on any of its days, before a day
    // is chosen).
    var hours = checked ? locationBlocks[checked.value] : null;
    function allow(box, allowed) {
      box.disabled = !allowed;
      if (!allowed) box.checked = false;
      box.closest('label').classList.toggle('is-disabled', !allowed);
    }
    var days = [];
    document.querySelectorAll('input[name="preferred_days[]"]').forEach(function (box) {
      allow(box, !hours || hours.hasOwnProperty(box.value));
      if (box.checked) days.push(box.value);
    });
    var openBlocks = null;
    if (hours) {
      if (!days.length) days = Object.keys(hours);
      openBlocks = [];
      days.forEach(function (day) { openBlocks = openBlocks.concat(hours[day]); });
    }
    document.querySelectorAll('input[name="availability_blocks[]"]').forEach(function (box) {
      allow(box, !openBlocks || openBlocks.indexOf(box.value) !== -1);
    });
    if (!twoRates) return;
    var key = (isOnline || alwaysNonresident) ? 'priceNonresident' : 'priceResident';
    document.querySelectorAll('[data-rate-price]').forEach(function (el) {
      el.textContent = el.dataset[key];
    });
  }
  radios.forEach(function (radio) { radio.addEventListener('change', refresh); });
  document.querySelectorAll('input[name="preferred_days[]"]').forEach(function (box) {
    box.addEventListener('change', refresh);
  });
  refresh();
})();
</script>
<?php ApplicationUI::minimalFooterHtml(); ?>
